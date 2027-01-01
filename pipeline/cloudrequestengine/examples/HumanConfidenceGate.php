<?php
/* *********************************************************************
 * This Original Work is copyright of 51 Degrees Mobile Experts Limited.
 * Copyright 2027 51 Degrees Mobile Experts Limited, Davidson House,
 * Forbury Square, Reading, Berkshire, United Kingdom RG1 3EU.
 *
 * This Original Work is licensed under the European Union Public Licence
 * (EUPL) v.1.2 and is subject to its terms as set out below.
 *
 * If a copy of the EUPL was not distributed with this file, You can obtain
 * one at https://opensource.org/licenses/EUPL-1.2.
 *
 * The 'Compatible Licences' set out in the Appendix to the EUPL (as may be
 * amended by the European Commission) shall be deemed incompatible for
 * the purposes of the Work and the provisions of the compatibility
 * clause in Article 5 of the EUPL shall not apply.
 *
 * If using the Work as, or as part of, a network application, by
 * including the attribution notice(s) required under Article 5 of the EUPL
 * in the end user terms of the application under an appropriate heading,
 * such notice(s) shall fulfill the requirements of that article.
 * ********************************************************************* */

// A Human Confidence gate in front of a retailer's product pages and price
// API, using only PHP and its curl extension. Run it, then open
// http://localhost:5151/products/1
//
//   _51DEGREES_RESOURCE_KEY=... _51DEGREES_LICENSE_KEY=... \
//     php HumanConfidenceGate.php
//
// It starts PHP's built-in web server with this file as the router, as
// php -S localhost:5151 HumanConfidenceGate.php does.
//
// Environment variables:
//   _51DEGREES_RESOURCE_KEY        goes in the holding page, and with none
//                                  the example says where to create one
//   _51DEGREES_LICENSE_KEY         stays on the server, and redeems
//   _51DEGREES_CLOUD_ENDPOINT      the API base, ending /api/v4/
//   _51DEGREES_EXAMPLE_HTTP_PORTS  the port, 5151 unless set
//   _51DEGREES_GA4_MEASUREMENT_ID  your GA4 measurement ID, G-..., to send
//                                  Human Confidence to Google Analytics
//   _51DEGREES_GA4_API_SECRET      a Measurement Protocol API secret for
//                                  that stream, which stays on the server
//   _51DEGREES_GA4_ENDPOINT        GA4's collect address, unless set

define('CLOUD', rtrim(getenv('_51DEGREES_CLOUD_ENDPOINT') ?:
    'https://cloud.51degrees.com/api/v4/', '/') . '/');
define('LICENSE', (string) getenv('_51DEGREES_LICENSE_KEY')); // stays on the server
define('RESOURCE', (string) getenv('_51DEGREES_RESOURCE_KEY')); // goes in the page
define('PORT', (int) explode(',', getenv('_51DEGREES_EXAMPLE_HTTP_PORTS') ?: '5151')[0]);
const KEEP_SECONDS = 30 * 60; // check again after 30 minutes
const TIMEOUT_MS = 2000; // a slow cloud can't hold up the website longer
const MAX_SEALED = 16384; // larger than any sealed value, never sent
define('GA4_ID', (string) getenv('_51DEGREES_GA4_MEASUREMENT_ID'));
define('GA4_SECRET', (string) getenv('_51DEGREES_GA4_API_SECRET')); // server only
// Google's validation server, /debug/mp/collect, answers with what is wrong
// with an event and collects nothing.
define('GA4_ENDPOINT', getenv('_51DEGREES_GA4_ENDPOINT') ?:
    'https://www.google-analytics.com/mp/collect');

/**
 * Redeems a sealed value with the cloud, for the session's transaction.
 *
 * @param string $sealed the sealed value the page sent
 * @param string $transaction the session's transaction value, or ''
 * @return string High, Medium or Low. Medium when the cloud can't be
 * reached or doesn't answer in 2 seconds
 */
function redeem(string $sealed, string $transaction): string
{
    // An empty or oversized value is never sent, and counts as Medium. So is
    // a value from a session with no transaction, which can't be tied to it.
    if ($sealed === '' || strlen($sealed) > MAX_SEALED || $transaction === '') {
        return 'Medium';
    }
    $curl = curl_init(CLOUD . 'hc/redeem');
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        // The License Key goes in a header, never the URL or the page.
        CURLOPT_HTTPHEADER => ['X-51D-License-Key: ' . LICENSE],
        // The cloud redeems the value only for the transaction it was made for.
        CURLOPT_POSTFIELDS => http_build_query([
            'sealedResult' => $sealed,
            'transaction' => $transaction
        ]),
        CURLOPT_TIMEOUT_MS => TIMEOUT_MS,
        CURLOPT_NOSIGNAL => true,
        CURLOPT_RETURNTRANSFER => true
    ]);
    $body = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if (!is_string($body)) {
        // The cloud couldn't be reached in time, so the value is Medium.
        return 'Medium';
    }
    // An error status counts as Medium.
    if ($status < 200 || $status > 299) {
        return 'Medium';
    }
    $json = json_decode($body, true);

    // An answer that isn't JSON, or any status other than success, counts
    // as Medium.
    return is_array($json) && ($json['status'] ?? null) === 'success' &&
        in_array($json['humanConfidence'] ?? null, ['High', 'Medium', 'Low'], true)
        ? $json['humanConfidence']
        : 'Medium';
}

/**
 * Sends the level to GA4 as the page's own event, fod, through the
 * Measurement Protocol, so it joins the visitor's visit. It sends only when
 * both GA4 settings are set and the page sent its GA4 client ID.
 *
 * @param string $answer High, Medium or Low
 * @param mixed $clientId the page's GA4 client ID, if it sent one
 * @param mixed $sessionId the page's GA4 session ID, if it sent one
 */
function sendToGa4(string $answer, $clientId, $sessionId): void
{
    if (GA4_ID === '' || GA4_SECRET === '' || !is_string($clientId) ||
        preg_match('/^[A-Za-z0-9_.-]{1,100}\z/', $clientId) !== 1) {
        return;
    }
    $params = ['derived_humanconfidence' => $answer];
    // The session ID joins the event to the visit the page's tag started.
    if (is_string($sessionId) && preg_match('/^[0-9]{1,15}\z/', $sessionId) === 1) {
        $params['session_id'] = (int) $sessionId;
    }
    $curl = curl_init(GA4_ENDPOINT .
        '?measurement_id=' . rawurlencode(GA4_ID) .
        '&api_secret=' . rawurlencode(GA4_SECRET));
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode([
            'client_id' => $clientId,
            'events' => [['name' => 'fod', 'params' => $params]]
        ]),
        CURLOPT_TIMEOUT_MS => TIMEOUT_MS,
        CURLOPT_NOSIGNAL => true,
        CURLOPT_RETURNTRANSFER => true
    ]);
    $body = curl_exec($curl);
    if (!is_string($body)) {
        // curl's error text can hold the URL, and so the API secret, so
        // only its kind is logged.
        error_log('GA4: ' . curl_strerror(curl_errno($curl)));

        return;
    }
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    // GA4 answers with no body. Its validation server answers with what is
    // wrong with the event, if anything.
    if ($status < 200 || $status > 299 || $body !== '') {
        error_log("GA4: {$status} {$body}");
    }
}

/**
 * The page an unchecked session gets. It loads the 51Degrees script with
 * the Resource Key and the session's transaction value, posts the sealed
 * value to /human-check, with the page's GA4 client ID and session ID when
 * GA4 is set up, and reloads.
 *
 * @param string $transaction the session's transaction value
 * @return string the page
 */
function holdingPage(string $transaction): string
{
    $script = htmlspecialchars(CLOUD . rawurlencode(RESOURCE) . '.js?transaction=' .
        rawurlencode($transaction));
    $ga4 = json_encode(GA4_ID, JSON_HEX_TAG | JSON_HEX_AMP);
    // Your Google tag, with no page view for this holding page.
    $tag = '';
    if (GA4_ID !== '') {
        $gtag = htmlspecialchars('https://www.googletagmanager.com/gtag/js?id=' . rawurlencode(GA4_ID));
        $tag = <<<HTML
<script async src="{$gtag}"></script>
<script>
window.dataLayer = window.dataLayer || [];
function gtag() { dataLayer.push(arguments); }
gtag('js', new Date());
gtag('config', {$ga4}, { send_page_view: false });
</script>

HTML;
    }

    return <<<HTML
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>One moment</title></head>
<body><p>One moment, please.</p>
{$tag}<script src="{$script}"></script>
<script>
var GA4 = {$ga4};
var sent = false;
function send(value) {
  if (sent) return;
  sent = true;
  var body = 'humanconfidence=' + encodeURIComponent(value || '');
  var posted = false;
  function post() {
    if (posted) return;
    posted = true;
    fetch('/human-check', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body
    }).finally(function () { location.reload(); });
  }
  if (!GA4 || typeof gtag === 'undefined') return post();
  // The GA4 client ID and session ID go with the sealed value, so the
  // server's event joins this visit. A blocked tag never answers, so the
  // page posts without them after a second.
  var asked = 0;
  function got(name) {
    return function (id) {
      if (id) body += '&' + name + '=' + encodeURIComponent(id);
      if (++asked === 2) post();
    };
  }
  gtag('get', GA4, 'client_id', got('ga_client_id'));
  gtag('get', GA4, 'session_id', got('ga_session_id'));
  setTimeout(post, 1000);
}
// If the script hasn't completed after 10 seconds, carry on without it.
setTimeout(function () { send(''); }, 10000);
if (typeof fod !== 'undefined') {
  fod.complete(function (data) {
    send(data.derived && data.derived.humanconfidence);
  });
}
</script></body></html>
HTML;
}

/**
 * Each session is kept on the server, under a random id in its cookie. A
 * cookie naming no session the server keeps gets a new one.
 */
class Sessions extends SessionHandler implements SessionUpdateTimestampHandlerInterface
{
    public function create_sid(): string
    {
        return bin2hex(random_bytes(32));
    }

    public function validateId($id): bool
    {
        return preg_match('/^[0-9a-f]{64}$/', $id) === 1 && $this->read($id) !== '';
    }

    public function updateTimestamp($id, $data): bool
    {
        return $this->write($id, $data);
    }
}

/**
 * Starts the request's session, or a new one with a cookie set on the
 * response.
 */
function startSession(): void
{
    ini_set('session.use_strict_mode', '1');
    session_set_save_handler(new Sessions(), true);
    session_name('sid');
    session_set_cookie_params(['path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
    // The pages set their own Cache-Control, so PHP adds none.
    session_cache_limiter('');
    session_start();
}

/**
 * The visitor's IP address. Behind a load balancer or CDN, take it from the
 * header yours sets instead.
 *
 * @return string the address
 */
function ipOf(): string
{
    return $_SERVER['REMOTE_ADDR'];
}

/**
 * The session's answer, if it's still fresh and was given for this IP
 * address. Otherwise null, and the session counts as unchecked.
 *
 * @return null|array{answer: string, until: int, ip: string} the answer
 */
function checked(): ?array
{
    $human = $_SESSION['human'] ?? null;

    return is_array($human) && $human['until'] > time() && $human['ip'] === ipOf()
        ? $human
        : null;
}

/**
 * Sends an answer.
 *
 * @param int $status the status code
 * @param string $body the body
 * @param array<string, string> $headers more headers
 */
function send(int $status, string $body, array $headers = []): void
{
    http_response_code($status);
    foreach (array_merge(['Content-Type' => 'text/html; charset=utf-8'], $headers) as $name => $value) {
        header("{$name}: {$value}");
    }
    echo $body;
}

// Printed when the server starts, with links to follow up.
const FIND_OUT_MORE = "Find out more:\n" .
    "\tThe Pipeline API: https://github.com/51Degrees/51degrees-php/tree/main/pipeline\n" .
    "\tThis gate, explained: https://51degrees.com/documentation/_services__cloud__human_confidence.html?utm_source=code&utm_medium=example&utm_campaign=51degrees-php&utm_content=examples-humanconfidencegate.php&utm_term=find-out-more-guide\n" .
    "\tHuman Confidence quick start: https://51degrees.com/documentation/_human_confidence__quickstart.html?utm_source=code&utm_medium=example&utm_campaign=51degrees-php&utm_content=examples-humanconfidencegate.php&utm_term=find-out-more-quickstart\n" .
    "\tContact us: https://51degrees.com/contact-us?utm_source=code&utm_medium=example&utm_campaign=51degrees-php&utm_content=examples-humanconfidencegate.php&utm_term=find-out-more-contact";

// Given in place of the gate when there is no Resource Key.
const NO_RESOURCE_KEY = 'Set _51DEGREES_RESOURCE_KEY to your Resource Key. Create a Resource Key at ' .
    'https://51degrees.com/configure?utm_source=code&utm_medium=example&utm_campaign=51degrees-php&utm_content=examples-humanconfidencegate.php&utm_term=resource-key-required';

/**
 * Answers the request PHP's built-in web server routed to this file.
 */
function serve(): void
{
    startSession();
    $method = $_SERVER['REQUEST_METHOD'];
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

    // The holding page posts the sealed value here.
    if ($method === 'POST' && $path === '/human-check') {
        $sealed = $_POST['humanconfidence'] ?? '';
        // Take the transaction value out of the session, so it's used once.
        $transaction = $_SESSION['transaction'] ?? '';
        unset($_SESSION['transaction']);
        $answer = redeem(is_string($sealed) ? $sealed : '', $transaction);
        if ($answer === 'Low') {
            error_log('Low: ' . ipOf() . ' ' . ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        }
        $_SESSION['human'] = ['answer' => $answer, 'until' => time() + KEEP_SECONDS, 'ip' => ipOf()];
        sendToGa4($answer, $_POST['ga_client_id'] ?? null, $_POST['ga_session_id'] ?? null);
        send(204, '');

        return;
    }

    // Pages for people. Unchecked sessions get the holding page first.
    if ($method === 'GET' && preg_match('~^/products/[^/]+$~', $path) === 1) {
        $human = checked();
        if ($human === null && RESOURCE === '') {
            send(
                200,
                '<p>' . htmlspecialchars(NO_RESOURCE_KEY) . "</p>\n<pre>" . htmlspecialchars(FIND_OUT_MORE) . '</pre>',
                ['Cache-Control' => 'no-store']
            );

            return;
        }
        if ($human === null) {
            // A random value ties the sealed value the page gets to this session.
            $_SESSION['transaction'] = $_SESSION['transaction'] ?? bin2hex(random_bytes(32));
            send(200, holdingPage($_SESSION['transaction']), ['Cache-Control' => 'no-store']);

            return;
        }
        if ($human['answer'] === 'High') {
            send(200, 'Product page with prices');

            return;
        }
        send(302, '', [
            'Location' => $human['answer'] === 'Low' ? '/automated-access' : '/challenge'
        ]);

        return;
    }

    // APIs answer only sessions the gate has let in.
    if ($method === 'GET' && preg_match('~^/api/prices/[^/]+$~', $path) === 1) {
        if ((checked()['answer'] ?? null) !== 'High') {
            send(403, '');

            return;
        }
        send(200, (string) json_encode(['price' => 19.99]), ['Content-Type' => 'application/json']);

        return;
    }
    if ($method === 'GET' && $path === '/challenge') {
        send(200, 'Your CAPTCHA, sign-in, or notice goes here.');

        return;
    }
    if ($method === 'GET' && $path === '/automated-access') {
        send(200, 'This page is for people. To use our prices in ' .
            'software, ask us about a data license.');

        return;
    }
    send(404, 'Not found');
}

if (PHP_SAPI === 'cli') {
    if (RESOURCE === '') {
        echo NO_RESOURCE_KEY . "\n" . FIND_OUT_MORE . "\n";
        exit(0);
    }
    // Run with php, start PHP's built-in web server with this file as the
    // router.
    echo 'Open http://localhost:' . PORT . "/products/1\n" . FIND_OUT_MORE . "\n";
    exit(proc_close(proc_open([PHP_BINARY, '-S', 'localhost:' . PORT, __FILE__], [], $pipes)));
}
serve();

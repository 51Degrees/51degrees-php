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

// A Human Confidence gate for a host whose TLS terminator or load balancer
// reports the visitor's JA4 and HTTP/2 settings, using only PHP and its
// curl extension. There is no holding page. The server sends what it
// measures to the cloud, and Human Confidence comes straight back. Run it,
// then open http://localhost:5151/products/1
//
//   _51DEGREES_LICENSE_KEY=... _51DEGREES_JA4_HEADER=x-ja4 \
//     _51DEGREES_H2_HEADER=x-h2 php HumanConfidenceJa4Gate.php
//
// It starts PHP's built-in web server with this file as the router, as
// php -S localhost:5151 HumanConfidenceJa4Gate.php does.
//
// Environment variables:
//   _51DEGREES_LICENSE_KEY         stays on the server
//   _51DEGREES_JA4_HEADER          the request header holding the JA4
//   _51DEGREES_H2_HEADER           the request header holding the HTTP/2
//                                  settings
//   _51DEGREES_CLOUD_ENDPOINT      the API base, ending /api/v4/
//   _51DEGREES_EXAMPLE_HTTP_PORTS  the port, 5151 unless set

define('CLOUD', rtrim(getenv('_51DEGREES_CLOUD_ENDPOINT') ?:
    'https://cloud.51degrees.com/api/v4/', '/') . '/');
define('LICENSE', (string) getenv('_51DEGREES_LICENSE_KEY')); // stays on the server
// The request headers your TLS terminator or load balancer puts the
// visitor's JA4 and HTTP/2 settings in. Without them the answer has no
// value.
define('JA4_HEADER', strtolower((string) getenv('_51DEGREES_JA4_HEADER')));
define('H2_HEADER', strtolower((string) getenv('_51DEGREES_H2_HEADER')));
define('PORT', (int) explode(',', getenv('_51DEGREES_EXAMPLE_HTTP_PORTS') ?: '5151')[0]);
const VALUES = 'derived.humanconfidence,derived.humanconfidencesource';
const KEEP_SECONDS = 30 * 60; // ask the cloud again after 30 minutes
const TIMEOUT_MS = 2000; // a slow cloud can't hold up the website longer
const MAX_BODY = 16384; // larger than any browser sends, never forwarded
// Headers on the cloud's list that a visitor can set to anything. They are
// never sent. protocol describes the connection, which only the server
// knows. Send the signature headers only if your server verifies Web Bot
// Auth. The last three are for your own server.
const DROPPED = ['protocol', 'request-method', 'id.usage', 'id.email', 'id.salt',
    'signature', 'signature-input', 'signature-agent',
    'cookie', 'authorization', 'proxy-authorization'];

/**
 * Calls the cloud, with a GET, or a POST of the form body when there is one.
 *
 * @param string $path the path after the API base
 * @param null|string $body the form body to post
 * @return mixed the JSON answer, or null for an error status or an answer
 * that isn't JSON
 * @throws RuntimeException only when the cloud can't be reached or doesn't
 * answer in 2 seconds
 */
function cloud(string $path, ?string $body = null)
{
    $curl = curl_init(CLOUD . $path);
    curl_setopt_array($curl, [
        CURLOPT_TIMEOUT_MS => TIMEOUT_MS,
        CURLOPT_NOSIGNAL => true,
        CURLOPT_RETURNTRANSFER => true
    ]);
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
    }
    $text = curl_exec($curl);
    if (!is_string($text)) {
        throw new RuntimeException(curl_error($curl));
    }
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($status < 200 || $status > 299) {
        return null;
    }

    return json_decode($text, true);
}

/**
 * The names of the request headers the cloud uses. Only these are sent.
 * PHP keeps nothing between requests, so they are read on each check.
 *
 * @return null|array<string> the names, or null when the cloud gave no list
 */
function cloudHeaders(): ?array
{
    $keys = cloud('evidencekeys');
    if (!is_array($keys)) {
        return null;
    }
    $names = [];
    foreach ($keys as $key) {
        if (is_string($key) && strpos($key, 'header.') === 0) {
            $names[] = strtolower(substr($key, 7));
        }
    }

    return $names;
}

/**
 * The visitor's IP address, JA4 and HTTP/2 settings, as your server sees
 * them. Behind a load balancer or CDN, take the address from the header
 * yours sets instead.
 *
 * @param array<string, string> $headers the request headers, named in
 * lower case
 * @return array{ip: string, ja4: null|string, h2: null|string} what was seen
 */
function visitor(array $headers): array
{
    return [
        'ip' => $_SERVER['REMOTE_ADDR'],
        'ja4' => (JA4_HEADER !== '' ? $headers[JA4_HEADER] ?? '' : '') ?: null,
        'h2' => (H2_HEADER !== '' ? $headers[H2_HEADER] ?? '' : '') ?: null
    ];
}

/**
 * Asks the cloud for the visitor's Human Confidence.
 *
 * @param array<string, string> $headers the request headers, named in
 * lower case
 * @return array<string, mixed> the answer to keep in the session. Medium
 * when the cloud can't be reached or doesn't answer in time
 */
function humanCheck(array $headers): array
{
    $seen = visitor($headers);
    $answer = 'Medium'; // for an error status or an answer that isn't JSON

    try {
        $names = cloudHeaders();
        if ($names !== null) {
            $evidence = array_intersect_key($headers, array_flip($names));
            foreach (DROPPED as $name) {
                unset($evidence[$name]);
            }
            // The Referer goes without its query string.
            if (isset($evidence['referer'])) {
                $evidence['referer'] = explode('?', $evidence['referer'], 2)[0];
            }
            // Only your TLS terminator's values count, never ones the
            // visitor sends.
            unset($evidence['ja4'], $evidence['h2']);
            if ($seen['ja4'] !== null) {
                $evidence['ja4'] = $seen['ja4'];
            }
            if ($seen['h2'] !== null) {
                $evidence['h2'] = $seen['h2'];
            }
            // The License Key goes in the body, never the URL.
            $evidence['license'] = LICENSE;
            $evidence['values'] = VALUES;
            unset($evidence['client-ip']);
            $evidence['client-ip'] = $seen['ip']; // set last, so no header can replace it
            $body = http_build_query($evidence);
            // Larger than any browser sends. Never forwarded, treated as Medium.
            $json = strlen($body) <= MAX_BODY ? cloud('json', $body) : null;
            $value = $json['derived']['humanconfidence'] ?? null;
            $answer = is_string($value) ? $value : 'Medium';
        }
    } catch (RuntimeException $error) {
        // The cloud couldn't be reached in time, so the value is Medium.
        error_log('51Degrees: ' . $error->getMessage());
        $answer = 'Medium';
    }
    if ($answer === 'Low') {
        error_log('Low: ' . $seen['ip'] . ' ' . ($headers['user-agent'] ?? ''));
    }

    return ['answer' => $answer, 'until' => time() + KEEP_SECONDS] + $seen;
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
 * The session's answer, if it's still fresh and was given for this IP
 * address, JA4 and HTTP/2 settings. Otherwise null, and the session
 * counts as unchecked.
 *
 * @param array<string, string> $headers the request headers, named in
 * lower case
 * @return null|array<string, mixed> the answer
 */
function checked(array $headers): ?array
{
    $human = $_SESSION['human'] ?? null;
    $seen = visitor($headers);

    return is_array($human) && $human['until'] > time() && $human['ip'] === $seen['ip'] &&
        $human['ja4'] === $seen['ja4'] && $human['h2'] === $seen['h2']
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
    "\tThis gate, explained: https://51degrees.com/documentation/_services__cloud__human_confidence.html?utm_source=code&utm_medium=example&utm_campaign=51degrees-php&utm_content=examples-humanconfidenceja4gate.php&utm_term=find-out-more-guide\n" .
    "\tHuman Confidence quick start: https://51degrees.com/documentation/_human_confidence__quickstart.html?utm_source=code&utm_medium=example&utm_campaign=51degrees-php&utm_content=examples-humanconfidenceja4gate.php&utm_term=find-out-more-quickstart\n" .
    "\tContact us: https://51degrees.com/contact-us?utm_source=code&utm_medium=example&utm_campaign=51degrees-php&utm_content=examples-humanconfidenceja4gate.php&utm_term=find-out-more-contact";

/**
 * Answers the request PHP's built-in web server routed to this file.
 */
function serve(): void
{
    startSession();
    $headers = array_change_key_case(getallheaders(), CASE_LOWER);
    $method = $_SERVER['REQUEST_METHOD'];
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

    // Pages for people. Unchecked sessions are checked first.
    if ($method === 'GET' && preg_match('~^/products/[^/]+$~', $path) === 1) {
        $human = checked($headers);
        if ($human === null) {
            $human = humanCheck($headers);
            $_SESSION['human'] = $human;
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
        if ((checked($headers)['answer'] ?? null) !== 'High') {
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
    // Run with php, start PHP's built-in web server with this file as the
    // router.
    echo 'Open http://localhost:' . PORT . "/products/1\n" . FIND_OUT_MORE . "\n";
    exit(proc_close(proc_open([PHP_BINARY, '-S', 'localhost:' . PORT, __FILE__], [], $pipes)));
}
serve();

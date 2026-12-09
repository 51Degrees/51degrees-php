<?php
/* *********************************************************************
 * This Original Work is copyright of 51 Degrees Mobile Experts Limited.
 * Copyright 2026 51 Degrees Mobile Experts Limited, Davidson House,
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

declare(strict_types=1);

/**
 * 51Did creator context demo server.
 *
 * Every 51Did the cloud issues carries a creator context, which binds
 * the identifier to the browser and connection it was created on. This
 * demo runs the flow the way production does, in three steps.
 *
 * 1. Create. The browser loads the 51Degrees client script, which runs
 *    the snippets the service asks for, sends what they collected, and
 *    hands the page the answer with the 51Did in it, created for the
 *    browser's own connection. The service issues an identifier only
 *    once those values are in, so a page asking for one by itself is
 *    told the page has not finished and is given nothing.
 * 2. Verify. The browser calls verify-full, so the cloud observes the
 *    browser's live connection, and sends what the snippets collected
 *    with the call so that this browser can be compared with the
 *    creator. Everything the cloud concluded, the signature outcome and
 *    the creator context verdict, comes back only as an encrypted result
 *    that the browser cannot read or forge.
 * 3. Redeem. The page hands the encrypted result to this server, which
 *    parses the 51Did, checks its signature offline against the
 *    published keys, then calls redeem through the DidClient with the
 *    51Did, the encrypted result, the session's transaction and the
 *    account's License Key, and receives the signature outcome, the true
 *    creator context verdict, when the verification happened
 *    (verifiedAt) and how long ago that was (secondsSinceVerified). The
 *    server acts on the verdict, then shows it to the page.
 *
 * A fresh transaction is made per page load and kept in the visitor's
 * session. The page sends it on the client script's address and with
 * verify-full, and the server redeems with the value from the session,
 * never one from the page, and takes it out of the session so it is used
 * once.
 *
 * What a run costs. Every call to the cloud is one use against the
 * subscription behind the resource key. A browser check makes two,
 * verify-full from the page and redeem from this server, so a
 * browser-based context check is two uses every time. The offline
 * signature check fetches the public key list once per DidClient
 * instance, which is one more use each time the list is fetched. Under
 * PHP's built-in server every request starts afresh, so this demo
 * fetches the list on every redemption, whereas an application server
 * keeping one client alive fetches it once a day, once as each key nears
 * its end, and at most once a minute while 51Dids arrive that fail their
 * signature or are dated past the keys it holds.
 *
 * Uses the 51Did package this demo is part of (PHP 8.1 or later), so run
 * `composer install` in the package's folder first, which is two folders
 * above this one (`pipeline/did` in 51degrees-php). Then from this folder
 * start the built-in server and open http://localhost:5151/ in a browser.
 *
 *   php -S localhost:5151 server.php
 *
 * The port is the php -S argument. Under the built-in server getenv()
 * sees the environment the php -S process was started with.
 *
 * Environment variables.
 *
 *   _51DEGREES_RESOURCE_KEY  required
 *   _51DEGREES_LICENSE_KEY   optional
 *   _51DEGREES_CLOUD_ENDPOINT        optional, the cloud API base including
 *                            the /api/v4/ segment, defaulting to
 *                            https://cloud.51degrees.com/api/v4/
 */

use fiftyone\pipeline\did\CloudException;
use fiftyone\pipeline\did\ContextOutcome;
use fiftyone\pipeline\did\DidClient;
use fiftyone\pipeline\did\FodId;
use fiftyone\pipeline\did\NotSupportedException;
use fiftyone\pipeline\did\SignatureOutcome;

// The package this demo is part of, through the package's own autoloader,
// so the demo exercises the checked-out code.
$autoload = __DIR__ . '/../../vendor/autoload.php';
if (!is_file($autoload)) {
    http_response_code(500);
    exit('Run composer install in the package folder, two folders above ' .
        'this demo, first.');
}
require $autoload;

/**
 * The value of an environment variable, read by its name and, when that
 * is not set or is empty, by the deprecated name it replaced, whose use is
 * written to the PHP error log.
 */
function readVariable(string $name, string $deprecated): string
{
    $value = (string) getenv($name);
    if ($value !== '') {
        return $value;
    }

    $value = (string) getenv($deprecated);
    if ($value !== '') {
        error_log("A value was read from the environment variable {$deprecated}, "
            . "which is deprecated. {$name} replaces it, so set that to the "
            . 'same value.');
    }

    return $value;
}

// The resource key is public by nature and names the account.
$resource = readVariable('_51DEGREES_RESOURCE_KEY', 'RESOURCE_KEY');
if (!$resource) {
    // The demo cannot run without the key, so the page says where to
    // create one, then gives the links to find out more. Having no key is
    // how a person running the demo from a fresh clone starts, so the page
    // is answered with success rather than an error status.
    $configure = htmlspecialchars(
        'https://51degrees.com/configure?utm_source=code&utm_medium=example&utm_campaign=51degrees-php&utm_content=examples-creator-context-web-server.php&utm_term=resource-key-required'
    );
    exit('<p>Set _51DEGREES_RESOURCE_KEY to the resource key of the page. '
        . 'The 51Degrees cloud service creates and checks the 51Did with '
        . "it. Create a resource key at <a href=\"{$configure}\">"
        . 'the configuration page</a>.</p>'
        . '<div id="find-out-more"><h3>Find out more</h3><ul>'
        . '<li>This example: <a href="https://github.com/51Degrees/51degrees-php/tree/main/pipeline/did">https://github.com/51Degrees/51degrees-php/tree/main/pipeline/did</a></li>'
        . '<li>The 51Did specification: <a href="https://github.com/51Degrees/specifications/tree/main/did-specification">https://github.com/51Degrees/specifications/tree/main/did-specification</a></li>'
        . '<li><a href="' . htmlspecialchars(
            'https://51degrees.com/documentation/_identifiers__index.html?utm_source=code&utm_medium=example&utm_campaign=51degrees-php&utm_content=examples-creator-context-web-server.php&utm_term=find-out-more-51did'
        ) . '">What a 51Did is</a></li>'
        . '<li><a href="' . htmlspecialchars(
            'https://51degrees.com/contact-us?utm_source=code&utm_medium=example&utm_campaign=51degrees-php&utm_content=examples-creator-context-web-server.php&utm_term=find-out-more-contact'
        ) . '">Contact us</a></li>'
        . '</ul></div>');
}

// Only an account that holds License Keys needs one to redeem, because
// the License Key is what keeps redemption to the acting party's own
// servers. An account holding none has nothing to check against, so the
// demo runs without it, and where the account does hold some the
// redemption reports the context unreadable.
$license = readVariable('_51DEGREES_LICENSE_KEY', 'LICENSE_KEY') ?: null;

// One client for the server. The endpoint argument is left null so the
// client reads _51DEGREES_CLOUD_ENDPOINT itself, the same variable the 51Degrees
// cloud request engine honours, and falls back to the public cloud. A
// host other than cloud.51degrees.com would be used to (a) use an on
// premise web server, or (b) use a privately hosted version of the
// 51Degrees cloud for performance reasons. This is the private hosting
// option of the cloud service. Both run the same service, so the demo
// works unchanged against either. The page receives the same base
// through its __API__ placeholder.
$client = new DidClient($resource, $license);

/**
 * The text with the Resource Key and the License Key left out. A key is
 * never shown, only whether one is set, and the cloud's errors can carry
 * the address of a request, which holds the Resource Key.
 */
function withoutKeys(string $text, string $resource, ?string $license): string
{
    $keys = array_filter([$resource, (string) $license], 'strlen');

    return str_replace($keys, '(the key that is set)', $text);
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// The session cookie holds the visitor's transaction, so no script on
// the page reads it and no other site's request carries it.
const SESSION_OPTIONS = [
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
];

/**
 * Answers the page with a status and a JSON body.
 *
 * @param array<string, mixed> $body
 */
function answerJson(int $status, array $body): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body);
}

if ($path === '/examples-main.min.css') {
    // The design system stylesheet, vendored beside this server exactly
    // as the other 51Degrees web examples vendor it. Its source of truth
    // is pattern-library/source/sass in the 51Degrees/documentation
    // repository.
    header('Content-Type: text/css');
    readfile(__DIR__ . '/examples-main.min.css');
    exit;
}

if ($path === '/redeem') {
    // The server-side step, and the lines a developer copies into their
    // own server. The 51Did arrives from the page in the URL-safe
    // alphabet, which tryFromBase64 accepts, and whatever else arrives
    // under that name (nothing, or an array from a repeated parameter) is
    // answered with the reason rather than raised. The License Key is
    // added by the client here and only here, so the browser never sees
    // it.
    // The transaction comes from the session and is taken out of it, so
    // a value the page sends is never used and each one redeems once. A
    // new redemption also replaces any earlier decision.
    session_start(SESSION_OPTIONS);
    $transaction = $_SESSION['transaction'] ?? '';
    unset($_SESSION['transaction'], $_SESSION['trusted51Did']);
    session_write_close();
    if (!is_string($transaction) || $transaction === '') {
        answerJson(400, ['errors' => [
            'This session holds no transaction to redeem with, so load '
            . 'the page again.',
        ]]);
        return;
    }
    $read = FodId::tryFromBase64($_GET['51did'] ?? null);
    if (!$read->ok) {
        answerJson(400, ['errors' => [
            'The 51did is not a valid 51Did (' . $read->status->value . ').',
        ]]);
        return;
    }
    $fodId = $read->fodId;
    try {
        // The offline check against the published keys, which needs no
        // sealed result. A production server could refuse here before
        // spending a redemption on a forged envelope. The demo carries on
        // so the page can show both answers side by side.
        $serverSignature = $client->verifySignature($fodId)
            ? 'verified'
            : 'invalid';
        $redeemed = $client->redeem(
            $fodId,
            sealedResult: (string) ($_GET['sealedResult'] ?? ''),
            transaction: $transaction
        );
    } catch (NotSupportedException $error) {
        // The host answering does not offer the creator context at all,
        // which the page reports as "not supported by this host".
        http_response_code(404);
        header('Content-Type: text/plain');
        echo 'The service at ' . $client->getEndpoint()
            . ' does not support the creator context.';
        return;
    } catch (InvalidArgumentException $error) {
        // The cloud refused the 51Did, and its message says why.
        answerJson(400, ['errors' => [withoutKeys($error->getMessage(), $resource, $license)]]);
        return;
    } catch (CloudException $error) {
        // Another status from the service, relayed with what it said.
        $status = $error->getStatusCode();
        answerJson($status >= 100 ? $status : 502, [
            'error' => withoutKeys($error->getMessage(), $resource, $license),
        ]);
        return;
    } catch (Throwable $error) {
        // The cloud could not be reached, or a key could not be read.
        answerJson(502, ['error' => 'redeem failed: '
            . withoutKeys($error->getMessage(), $resource, $license)]);
        return;
    }
    // The server acts on the verdict before the page hears it. Here it
    // trusts the 51Did for the rest of the session only when the
    // signature and the creator context both verified, and records the
    // decision in its log. Every other outcome leaves it untrusted.
    $trusted = $redeemed->signature === SignatureOutcome::Verified
        && $redeemed->context === ContextOutcome::Verified;
    session_start(SESSION_OPTIONS);
    $_SESSION['trusted51Did'] = $trusted ? $_GET['51did'] : null;
    session_write_close();
    error_log('51Did ' . ($trusted ? 'trusted' : 'not trusted')
        . ', signature ' . $redeemed->signature->value
        . ', creator context ' . $redeemed->context->value);
    // The cloud's own shape (signature, context, factors when present,
    // verifiedAt, secondsSinceVerified) plus the offline check and the
    // server's decision, which the page shows when it knows the field and
    // ignores otherwise.
    $answer = $redeemed->toArray();
    $answer['serverSignature'] = $serverSignature;
    $answer['trusted'] = $trusted;
    answerJson($redeemed->statusCode, $answer);
    return;
}

if ($path === '/') {
    // A fresh transaction for this page load, kept in the session for
    // the redemption. The page tells caches not to store it, so no other
    // visitor is given this value.
    session_start(SESSION_OPTIONS);
    $_SESSION['transaction'] = bin2hex(random_bytes(16));
    session_write_close();
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo strtr(file_get_contents(__DIR__ . '/page.html'), [
        '__RESOURCE__' => $resource,
        '__CHALLENGE__' => $_SESSION['transaction'],
        '__API__' => $client->getEndpoint(),
    ]);
    return;
}

http_response_code(404);

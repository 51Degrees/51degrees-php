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

declare(strict_types=1);

namespace fiftyone\pipeline\did;

use Closure;
use Composer\InstalledVersions;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Sends the requests of {@see DidClient} and {@see HumanConfidenceClient}
 * to the cloud through one transport, which follows no redirect, reads a
 * redeem answer or throws as its status says, and replaces the license
 * key, resource key, sealed result and transaction whole in every message
 * and body an exception carries.
 *
 * @internal Used by {@see DidClient} and {@see HumanConfidenceClient}.
 */
final class CloudCaller
{
    /** Seconds the default transport waits for the cloud. */
    private const TIMEOUT_SECONDS = 30;

    /** @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/human-confidence.md */
    private const PART_LENGTH = 12;

    private string $endpoint;
    private ?string $licenseKey;
    private Closure $transport;

    /** Whether the transport is the default one, whose exceptions are ours. */
    private bool $isDefaultTransport;

    /**
     * The sealed result and transaction of the redeem call being made,
     * which are hidden as the license key is.
     *
     * @var string[]
     */
    private array $sentSecrets = [];

    /**
     * The path segments, such as a resource key, left out of an endpoint a
     * message names and hidden wherever else they appear.
     *
     * @var string[]
     */
    private array $unnamed;

    /**
     * @param string $endpoint The API base, ending in one slash.
     * @param string|null $licenseKey The license key, hidden in every
     *     message and body an exception carries, or null.
     * @param callable|null $transport An HTTP transport for tests, called as
     *     `$transport(string $method, string $url, string[] $headers,
     *     string $body): array{status: int, body: string}` and throwing a
     *     {@see RuntimeException} on a transport failure. The default uses
     *     `file_get_contents` with a stream context that follows no
     *     redirect.
     * @param string[] $unnamed Path segments, such as a resource key, left
     *     out of an endpoint a message names and hidden in every message and
     *     body an exception carries.
     */
    public function __construct(
        string $endpoint,
        ?string $licenseKey,
        ?callable $transport,
        array $unnamed = []
    ) {
        $this->endpoint = $endpoint;
        $this->licenseKey = $licenseKey;
        $this->unnamed = $unnamed;
        $this->isDefaultTransport = $transport === null;
        $this->transport = $transport === null
            ? Closure::fromCallable([self::class, 'defaultTransport'])
            : Closure::fromCallable($transport);
    }

    /**
     * The API base, ending in exactly one slash: the one given, or else the
     * one in the `_51DEGREES_CLOUD_ENDPOINT` environment variable, or else
     * {@see DidClient::DEFAULT_ENDPOINT}.
     */
    public static function endpointFrom(?string $given): string
    {
        $base = $given;
        if ($base === null || $base === '') {
            $variable = getenv(DidClient::CLOUD_ENDPOINT_VARIABLE);
            $base = $variable !== false && $variable !== ''
                ? $variable
                : DidClient::DEFAULT_ENDPOINT;
        }
        return rtrim($base, '/') . '/';
    }

    /**
     * Makes one redeem call, a POST of the form given to the path under the
     * API base, and never repeats it, because a sealed result redeems
     * once. A 200 or a 503 is read by `$read`. A 400 throws an
     * {@see InvalidArgumentException} carrying the cloud's message, a 404 a
     * {@see NotSupportedException} naming the URL, and any other status a
     * {@see CloudException}. The secrets given are hidden in all of these,
     * as the license key is.
     *
     * @template T
     * @param array<string, string> $form
     * @param array<?string> $secrets Each sealed result and transaction
     *     value sent, under any name.
     * @param string $feature What the remote server offers at the path, for
     *     the message of a 404.
     * @param callable(int, string): T $read Reads a 200 or a 503.
     * @return T
     *
     * @throws RuntimeException when the cloud cannot be reached.
     */
    public function redeem(
        string $path,
        array $form,
        array $secrets,
        string $feature,
        callable $read
    ): mixed {
        $this->sentSecrets = array_values(array_filter(
            $secrets,
            static fn (?string $value): bool => $value !== null && $value !== ''
        ));
        try {
            $response = $this->request('POST', $path, [], $form);
        } catch (Throwable $exception) {
            $this->sentSecrets = [];
            throw $exception;
        }
        try {
            $status = $response['status'];
            $body = $response['body'];
            if ($status === 200 || $status === 503) {
                // The reason there is no Value leaves out what was sent.
                $body = $this->hidden()->hideInMembers($body, 'humanConfidenceNullReason');
                return $read($status, $this->withoutLicenseKey($body));
            }
            if ($status === 400) {
                throw new InvalidArgumentException(
                    "The redeem endpoint answered {$status}: "
                    . $this->errorsText(json_decode($body, true), $body)
                );
            }
            if ($status === 404) {
                throw new NotSupportedException(
                    $status,
                    $this->hide($body),
                    'The remote server at ' . $this->endpoint . $path
                    . " does not offer {$feature}."
                );
            }
            $safe = $this->hide($body);
            throw new CloudException(
                $status,
                $safe,
                "The redeem endpoint answered {$status}: " . self::start($safe)
            );
        } catch (Throwable $exception) {
            // Its message is made from hidden text, and the values are hidden
            // in its stack trace here.
            throw $this->hidden()->cleanTrace($exception);
        } finally {
            $this->sentSecrets = [];
        }
    }

    /**
     * Sends one request to the cloud through the transport. A redirect is
     * not followed, and an answer from 300 to 399 is thrown as a
     * {@see CloudException} whose message names the endpoint and the status
     * and holds no key, sealed result or transaction.
     *
     * @param array<string, string> $query
     * @param array<string, string>|null $form A form body to POST, or null.
     * @param string[] $extraHeaders Headers to add to the defaults.
     * @return array{status: int, body: string}
     *
     * @throws CloudException when the cloud answers with a redirect.
     * @throws RuntimeException when the transport fails or answers in the
     *     wrong shape.
     */
    public function request(
        string $method,
        string $path,
        array $query = [],
        ?array $form = null,
        array $extraHeaders = []
    ): array {
        $url = $this->endpoint . $path;
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $headers = [
            'User-Agent: ' . self::userAgent(),
            'Accept: application/json',
            ...$extraHeaders,
        ];
        $body = '';
        if ($form !== null) {
            $body = http_build_query($form, '', '&', PHP_QUERY_RFC3986);
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            $headers[] = 'Content-Length: ' . strlen($body);
        }
        try {
            $response = ($this->transport)($method, $url, $headers, $body);
        } catch (Throwable $exception) {
            // The transport's own exception, with its message and its stack
            // trace hidden, and all else in it as it was.
            $hidden = $this->hidden();
            if ($this->isDefaultTransport) {
                $hidden->cleanTrace($exception);
            }
            throw $hidden->clean($exception);
        }
        try {
            if (!is_array($response)
                || !isset($response['status'], $response['body'])
                || !is_int($response['status'])
                || !is_string($response['body'])
            ) {
                throw new RuntimeException(
                    'The transport must answer with status and body.'
                );
            }
            if (isset($response['warning']) && is_string($response['warning'])) {
                trigger_error(
                    $this->hide($response['warning']),
                    E_USER_WARNING
                );
            }
            $status = $response['status'];
            if ($status >= 300 && $status <= 399) {
                // The message names the endpoint and the status only, and the
                // exception carries an empty body.
                throw new CloudException(
                    $status,
                    '',
                    'The endpoint ' . $this->named($path) . " answered {$status}, "
                    . 'a redirect, which the client does not follow.'
                );
            }
        } catch (Throwable $exception) {
            // Its message is made here, from hidden text.
            throw $this->hidden()->cleanTrace($exception);
        }
        return ['status' => $status, 'body' => $response['body']];
    }

    /**
     * The endpoint's URL for a message, being the API base and the path
     * with no unnamed segment and no query, and the keys hidden.
     */
    private function named(string $path): string
    {
        $segments = array_filter(
            explode('/', $path),
            fn (string $segment): bool => $segment !== ''
                && !in_array($segment, $this->unnamed, true)
                && !in_array(rawurldecode($segment), $this->unnamed, true)
        );
        return $this->hide($this->endpoint . implode('/', $segments));
    }

    /**
     * The default transport, `file_get_contents` with a stream context.
     * `ignore_errors` keeps the body of an error response, so the caller
     * sees what the service said rather than a bare warning.
     * `follow_location` is off, so a redirect comes back as it was answered
     * and nothing is sent to the Location it names.
     *
     * @param string[] $headers
     * @return array{status: int, body: string, warning: ?string}
     *
     * @throws RuntimeException when no response arrives.
     */
    private static function defaultTransport(
        string $method,
        string $url,
        array $headers,
        string $body
    ): array {
        $options = [
            'method' => $method,
            'header' => implode("\r\n", $headers) . "\r\n",
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => self::TIMEOUT_SECONDS,
        ];
        if ($body !== '') {
            $options['content'] = $body;
        }
        $context = stream_context_create(['http' => $options]);
        // Before PHP 8.4, PHP gives the response headers only in
        // $http_response_header, and sets it only in a function that has
        // that variable. Being set first, it is not read as the predefined
        // variable PHP 8.5 deprecates.
        $http_response_header = [];
        // From PHP 8.4 the headers are kept until the next HTTP request, so
        // they are cleared first, as a stream that is not HTTP sets none.
        if (function_exists('http_clear_last_response_headers')) {
            http_clear_last_response_headers();
        }
        // A connection failure gives a warning and false. The warning is
        // taken as the reason in the exception below.
        $reason = null;
        set_error_handler(
            static function (int $level, string $message) use (&$reason): bool {
                $reason = $message;
                return true;
            },
            E_WARNING
        );
        try {
            $response = file_get_contents($url, false, $context);
        } finally {
            restore_error_handler();
        }
        if ($response === false) {
            throw new RuntimeException(
                "No response from {$url}." .
                ($reason === null ? '' : " {$reason}")
            );
        }
        $status = 0;
        // The response headers, the status line first. With no redirect
        // followed there is one status line.
        $responseHeaders = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?? [])
            : $http_response_header;
        foreach ($responseHeaders as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $match)) {
                $status = (int) $match[1];
            }
        }
        // A warning from a request that was answered is not expected. It
        // goes back with the answer, so that request() raises it again with
        // the license key masked.
        return ['status' => $status, 'body' => $response, 'warning' => $reason];
    }

    /**
     * The User-Agent naming the package and its installed version. The
     * version comes from Composer's record of what is installed, so a
     * development checkout reports its branch rather than a number.
     */
    private static function userAgent(): string
    {
        $version = 'unknown';
        if (class_exists(InstalledVersions::class)) {
            try {
                $installed = InstalledVersions::getPrettyVersion(
                    DidClient::PACKAGE_NAME
                );
                if (is_string($installed) && $installed !== '') {
                    $version = $installed;
                }
            } catch (Throwable $exception) {
                // Not installed through Composer, so the version is unknown.
            }
        }
        return DidClient::PACKAGE_NAME . '/' . $version;
    }

    /**
     * The cloud's `errors` text from a 400 body, or the body itself where
     * there is none.
     *
     * @param mixed $json
     */
    public function errorsText($json, string $body): string
    {
        if (is_array($json) && isset($json['errors'])
            && is_array($json['errors'])
        ) {
            $messages = [];
            foreach ($json['errors'] as $error) {
                if (is_string($error)) {
                    $messages[] = $error;
                }
            }
            if ($messages !== []) {
                return $this->hide(implode(' ', $messages));
            }
        }
        return $this->excerpt($body);
    }

    /**
     * The text with the license key, if one was given, each key of several
     * joined in it with a comma or a vertical bar, the unnamed path
     * segments such as the resource key, and the sealed result and
     * transaction of the redeem call being made, each replaced whole, as
     * {@see HiddenText::hide()} replaces them, however the text writes them.
     */
    public function hide(string $text): string
    {
        return $this->hidden()->hide($text);
    }

    /**
     * Leaves the keys out of what var_dump() and print_r() show.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['endpoint' => $this->endpoint];
    }

    /** Hides the values of this client and of the call being made. */
    private function hidden(): HiddenText
    {
        return new HiddenText(
            HiddenText::licenseKeys($this->licenseKey),
            [...$this->unnamed, ...$this->sentSecrets],
            part: self::PART_LENGTH
        );
    }

    /**
     * The body of an answer that worked, with the license key hidden in it.
     */
    public function withoutLicenseKey(string $body): string
    {
        return (new HiddenText(HiddenText::licenseKeys($this->licenseKey)))
            ->hideInJson($body);
    }

    /**
     * The start of a body for a message, so a page of HTML stays short.
     * The values {@see CloudCaller::hide()} replaces are replaced before the
     * body is cut short.
     */
    public function excerpt(string $body): string
    {
        return self::start($this->hide($body));
    }

    /** The start of a text. */
    private static function start(string $text): string
    {
        $trimmed = trim($text);
        return strlen($trimmed) > 200
            ? substr($trimmed, 0, 200) . '...'
            : $trimmed;
    }
}

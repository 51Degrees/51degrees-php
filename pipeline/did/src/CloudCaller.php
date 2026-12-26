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

    /**
     * Stands in for the whole of each license key, resource key, sealed
     * result or transaction in a message or a body carried by an exception.
     */
    private const HIDDEN = '(hidden)';

    private string $endpoint;
    private ?string $licenseKey;
    private Closure $transport;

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
            $status = $response['status'];
            $body = $response['body'];
            if ($status === 200 || $status === 503) {
                return $read($status, $body);
            }
            if ($status === 400) {
                throw new InvalidArgumentException(
                    $this->errorsText(json_decode($body, true), $body)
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
            throw new CloudException(
                $status,
                $this->hide($body),
                "The redeem endpoint answered {$status}: "
                . $this->excerpt($body)
            );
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
        } catch (RuntimeException $exception) {
            // The transport's message is given with the license key, sealed
            // result and transaction hidden.
            throw new RuntimeException(
                $this->hide($exception->getMessage())
            );
        }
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
     * transaction of the redeem call being made, each replaced whole by
     * {@see CloudCaller::HIDDEN}. Each is replaced as it is, as
     * rawurlencode() and urlencode() write it, and as JSON writes it, with
     * and without escaped slashes and Unicode, the license key in any
     * letter case. Each form is looked for in the text as it came, and
     * matches that overlap or touch are replaced as one, so hiding one
     * value can't leave part of another.
     */
    public function hide(string $text): string
    {
        // Each form, and whether it is found in any letter case.
        $forms = [];
        foreach ([...$this->sentSecrets, ...$this->unnamed] as $value) {
            foreach (self::writtenForms($value) as $form) {
                $forms[$form] = false;
            }
        }
        if ($this->licenseKey !== null) {
            $keys = preg_split('/[,|]/', $this->licenseKey) ?: [];
            foreach ([$this->licenseKey, ...array_map('trim', $keys)] as $key) {
                foreach (self::writtenForms($key) as $form) {
                    $forms[$form] = true;
                }
            }
        }
        $lower = strtolower($text);
        $ranges = [];
        foreach ($forms as $form => $anyCase) {
            $form = (string) $form;
            self::addMatches(
                $anyCase ? $lower : $text,
                $anyCase ? strtolower($form) : $form,
                $ranges
            );
        }
        if (count($ranges) === 0) {
            return $text;
        }
        // Matches that overlap or touch are replaced as one, so hiding one
        // value can't leave part of another.
        ksort($ranges);
        $result = '';
        $covered = -1;
        foreach ($ranges as $start => $end) {
            if ($start > $covered) {
                $from = max($covered, 0);
                $result .= substr($text, $from, $start - $from) . self::HIDDEN;
            }
            $covered = max($covered, $end);
        }

        return $result . substr($text, $covered);
    }

    /**
     * Adds to the ranges where the value is in the text, each by its start
     * with its end, the matches that overlap included. A sealed result
     * comes from the browser and can be any length, so no expression is
     * made from a value, and the text is never gone back over after a part
     * match, so no value can make this slow (the Knuth-Morris-Pratt search).
     *
     * @param array<int, int> $ranges
     */
    private static function addMatches(string $text, string $value, array &$ranges): void
    {
        $length = strlen($value);
        $end = strlen($text);
        if ($length === 0 || $length > $end) {
            return;
        }
        // For each part match, the longest shorter one that ends at the same
        // place.
        $shorter = [0];
        for ($i = 1, $matched = 0; $i < $length; ++$i) {
            while ($matched > 0 && $value[$matched] !== $value[$i]) {
                $matched = $shorter[$matched - 1];
            }
            if ($value[$matched] === $value[$i]) {
                ++$matched;
            }
            $shorter[] = $matched;
        }
        $first = -1;
        $last = -1;
        for ($i = 0, $matched = 0; $i < $end; ++$i) {
            while ($matched > 0 && $value[$matched] !== $text[$i]) {
                $matched = $shorter[$matched - 1];
            }
            if ($value[$matched] === $text[$i]) {
                ++$matched;
            }
            if ($matched === $length) {
                $start = $i + 1 - $length;
                if ($start > $last) {
                    $first = $start;
                }
                $last = $i + 1;
                $ranges[$first] = max($ranges[$first] ?? 0, $last);
                $matched = $shorter[$matched - 1];
            }
        }
    }

    /**
     * The ways a value can be written in a response body: as it is, URL
     * encoded both ways, and as the inside of a JSON string with each of
     * the escapings PHP writes.
     *
     * @return string[]
     */
    private static function writtenForms(string $value): array
    {
        $forms = [$value, rawurlencode($value), urlencode($value)];
        $flags = [
            0,
            JSON_UNESCAPED_SLASHES,
            JSON_UNESCAPED_UNICODE,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ];
        foreach ($flags as $flag) {
            $json = json_encode($value, $flag);
            if (is_string($json)) {
                $forms[] = substr($json, 1, -1);
            }
        }
        // Some JSON writers escape these too, such as + as \u002B.
        $forms[] = (string) preg_replace_callback(
            '/[+&<>\'"`]/',
            static fn (array $match): string => sprintf('\\u%04x', ord($match[0])),
            $value
        );

        return $forms;
    }

    /**
     * The start of a body for a message, so a page of HTML stays short.
     * The values {@see CloudCaller::hide()} replaces are replaced before the
     * body is cut short.
     */
    public function excerpt(string $body): string
    {
        $trimmed = trim($this->hide($body));
        return strlen($trimmed) > 200
            ? substr($trimmed, 0, 200) . '...'
            : $trimmed;
    }
}

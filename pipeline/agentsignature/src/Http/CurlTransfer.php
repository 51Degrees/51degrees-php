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

namespace fiftyone\pipeline\agentsignature\Http;

/**
 * A request curl makes, through its own multi handle so that it runs only
 * while it is waited on, and is left as it is between waits. The time limit
 * counts only the waits. curl's own limits count from when the request
 * started, so they are set to the longest curl takes, and this class ends the
 * request.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#obtaining-the-key
 */
final class CurlTransfer implements HttpTransfer
{
    /** The longest time limit curl takes, in milliseconds, about 25 days. */
    private const LONGEST_MS = 2147483647;

    private string $url;

    private int $maxBytes;

    /** @var null|\CurlHandle|resource */
    private $handle;

    /** @var null|\CurlMultiHandle|resource */
    private $multi;

    private string $body = '';

    private bool $tooLarge = false;

    /** @var array<string, array<string>> */
    private array $headers = [];

    private ?HttpResponse $response = null;

    private bool $couldNotConnect = false;

    private bool $answered = false;

    private WaitLimit $limit;

    /**
     * @param array<string, string> $headers
     * @param null|string $caFile the certificate authorities to trust in
     *   place of the system's, or null
     * @param null|string $connectTo the address and port to connect to,
     *   joined by '|', in place of resolving the host, or null
     * @param null|string $failure the reason the fetch fails with no
     *   request made, or null to make the request
     */
    public function __construct(string $url, array $headers, int $maxBytes, int $timeoutMs, ?string $caFile = null, ?string $connectTo = null, ?string $failure = null)
    {
        $this->url = $url;
        $this->maxBytes = $maxBytes;
        $this->limit = new WaitLimit(max(1, $timeoutMs));
        if ($failure !== null) {
            $this->response = HttpResponse::failed($url, $failure);

            return;
        }
        if (!function_exists('curl_init')) {
            $this->response = HttpResponse::failed($url, 'the curl extension is not loaded');

            return;
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $handle = curl_init();
        curl_setopt_array($handle, [
            CURLOPT_URL => $url,
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            // Without a limit of its own, curl takes 300 s to connect at most.
            CURLOPT_TIMEOUT_MS => self::LONGEST_MS,
            CURLOPT_CONNECTTIMEOUT_MS => self::LONGEST_MS,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HEADERFUNCTION => [$this, 'onHeader'],
            CURLOPT_WRITEFUNCTION => [$this, 'onBody'],
        ]);
        if ($caFile !== null) {
            curl_setopt($handle, CURLOPT_CAINFO, $caFile);
        }
        if ($connectTo !== null) {
            // curl connects to this address whatever the host, and keeps
            // the host for the certificate check, SNI and the Host header.
            // An empty proxy turns off any proxy the environment names.
            [$address, $port] = explode('|', $connectTo);
            $address = strpos($address, ':') !== false ? '[' . $address . ']' : $address;
            curl_setopt_array($handle, [
                CURLOPT_CONNECT_TO => ['::' . $address . ':' . $port],
                CURLOPT_PROXY => '',
            ]);
        }
        $this->handle = $handle;
        $this->multi = curl_multi_init();
        curl_multi_add_handle($this->multi, $handle);
        $running = 0;
        curl_multi_exec($this->multi, $running);
    }

    public function __destruct()
    {
        $this->release();
    }

    /**
     * @param \CurlHandle|resource $handle
     */
    public function onHeader($handle, string $line): int
    {
        $trimmed = trim($line);
        if (stripos($trimmed, 'HTTP/') === 0) {
            // A new response, such as after 100 Continue, starts again.
            $this->headers = [];
        } elseif (strpos($trimmed, ':') !== false) {
            [$name, $value] = explode(':', $trimmed, 2);
            $name = strtolower(trim($name));
            $value = trim($value);
            $this->headers[$name][] = $value;
            if ($name === 'content-length' && ctype_digit($value) &&
                (int) $value > $this->maxBytes) {
                $this->tooLarge = true;

                return 0;
            }
        }

        return strlen($line);
    }

    /**
     * @param \CurlHandle|resource $handle
     */
    public function onBody($handle, string $data): int
    {
        if (strlen($this->body) + strlen($data) > $this->maxBytes) {
            $this->tooLarge = true;

            return 0;
        }
        $this->body .= $data;

        return strlen($data);
    }

    public function wait(int $milliseconds): ?HttpResponse
    {
        if ($this->response === null && $this->multi === null) {
            $this->response = HttpResponse::failed($this->url, 'the request was closed');
        }
        if ($this->response !== null) {
            return $this->response;
        }
        $end = hrtime(true) + max(0, $milliseconds) * 1000000;
        $this->limit->begin();
        try {
            do {
                // curl_multi_exec can use up the sign that the address has
                // answered, so this looks for it first.
                $this->select(0);
                $running = 0;
                curl_multi_exec($this->multi, $running);
                $done = curl_multi_info_read($this->multi);
                if ($done !== false || $running === 0) {
                    $this->finish(is_array($done) ? (int) $done['result'] : CURLE_OK);

                    return $this->response;
                }
                if ($this->limit->leftNs() <= 0) {
                    $this->finish(CURLE_OPERATION_TIMEDOUT);

                    return $this->response;
                }
                $left = ($end - hrtime(true)) / 1e9;
                if ($left <= 0) {
                    return null;
                }
                $this->select(max(0, min($left, $this->limit->leftNs() / 1e9, 0.05)));
            } while (true);
        } finally {
            $this->limit->end();
        }
    }

    /**
     * Whether the request failed because curl could not connect.
     */
    public function couldNotConnect(): bool
    {
        return $this->couldNotConnect;
    }

    /**
     * Whether the address has taken the connection or refused it. curl's
     * socket is ready then. Where curl connects within one call, it is not
     * ready again until the server speaks, so what curl says of the
     * connection counts too, which some versions of curl say only after TLS.
     * An address that shows neither sign counts as one that has not answered.
     */
    public function hasAnswered(): bool
    {
        if ($this->answered || $this->handle === null) {
            return $this->answered;
        }
        // For a port it doesn't know yet, curl gives 0 or -1, and PHP on
        // Windows gives that -1 as 4294967295.
        $port = curl_getinfo($this->handle, CURLINFO_PRIMARY_PORT);

        return curl_getinfo($this->handle, CURLINFO_CONNECT_TIME) > 0 ||
            ($port > 0 && $port <= 65535);
    }

    /**
     * Ends the request and closes its connection. curl holds this object for
     * its callbacks, so dropping it is not enough.
     */
    public function close(): void
    {
        $this->release();
    }

    /**
     * Waits until curl's socket is ready, for at most the time given, and
     * keeps that it was. It is ready once the address has answered.
     */
    private function select(float $seconds): void
    {
        $ready = curl_multi_select($this->multi, $seconds);
        if ($ready > 0) {
            $this->answered = true;
        } elseif ($ready < 0 && $seconds > 0) {
            // A select that fails returns at once.
            usleep(1000);
        }
    }

    private function finish(int $result): void
    {
        $this->couldNotConnect = $result === CURLE_COULDNT_CONNECT;
        $status = (int) curl_getinfo($this->handle, CURLINFO_RESPONSE_CODE);
        $final = (string) curl_getinfo($this->handle, CURLINFO_EFFECTIVE_URL);
        $error = $result === CURLE_OK ? null : curl_strerror($result);
        if ($this->tooLarge) {
            $this->response = new HttpResponse($status, $this->headers, null, $final === '' ? $this->url : $final);
        } elseif ($error !== null) {
            $this->response = HttpResponse::failed($this->url, $error);
        } else {
            $this->response = new HttpResponse($status, $this->headers, $this->body, $final === '' ? $this->url : $final);
        }
        $this->release();
    }

    private function release(): void
    {
        if ($this->multi !== null && $this->handle !== null) {
            curl_multi_remove_handle($this->multi, $this->handle);
        }
        $this->handle = null;
        $this->multi = null;
    }
}

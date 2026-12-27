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
 * Asks whether an address answers, with a connection of its own that sends
 * nothing and closes. curl says that it has connected only once TLS is done
 * too in some of its versions, and its own limit on connecting covers TLS as
 * well, so neither says how long an address took to answer.
 */
final class ConnectionCheck
{
    /** @var null|resource The connection, or null where it could not start. */
    private $socket = null;

    /**
     * Starts the connection and waits for nothing.
     *
     * @param string $connectTo the address and port, joined by '|'
     */
    public function __construct(string $connectTo)
    {
        [$address, $port] = explode('|', $connectTo);
        $address = strpos($address, ':') !== false ? '[' . $address . ']' : $address;
        // PHP warns where the connection fails at once, which curl reports
        // for its own.
        set_error_handler(static fn (): bool => true);
        try {
            $socket = stream_socket_client(
                'tcp://' . $address . ':' . $port,
                $code,
                $message,
                0,
                STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT
            );
            $this->socket = $socket === false ? null : $socket;
        } catch (\Error $e) {
            // disable_functions can turn stream_socket_client off.
            $this->socket = null;
        } finally {
            restore_error_handler();
        }
    }

    public function __destruct()
    {
        if ($this->socket !== null) {
            fclose($this->socket);
        }
    }

    /**
     * Whether the address has neither taken the connection nor refused it.
     * It is false where the connection could not start, as nothing is known
     * of the address then.
     */
    public function isSilent(): bool
    {
        if ($this->socket === null) {
            return false;
        }
        $read = null;
        $write = [$this->socket];
        // Windows reports a refused connection here.
        $except = [$this->socket];
        set_error_handler(static fn (): bool => true);
        try {
            return stream_select($read, $write, $except, 0) === 0;
        } finally {
            restore_error_handler();
        }
    }
}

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
 * A host name lookup run in a PHP process of its own, which the request
 * reads without waiting on it, so a slow lookup holds no request past the
 * time it can spare. The process prints the addresses as a JSON list and
 * is stopped when the lookup is no longer wanted.
 */
final class ChildLookup
{
    /**
     * The code the process runs with the host name as its one argument. It
     * prints the IPv4 and IPv6 addresses, IPv4 first, as a JSON list.
     */
    public const CODE = '$h = $argv[1]; set_error_handler(static fn (): bool => true); ' .
        '$a = gethostbynamel($h); $a = is_array($a) ? $a : []; ' .
        '$r = dns_get_record($h, DNS_AAAA); if (is_array($r)) { foreach ($r as $x) { ' .
        'if (isset($x[\'ipv6\'])) { $a[] = (string) $x[\'ipv6\']; } } } echo json_encode($a);';

    /**
     * The most output read from the process. Its list of addresses is far
     * shorter.
     */
    public const MAX_OUTPUT_BYTES = 65536;

    /**
     * The error number stream_select gives where a signal interrupted it, as
     * on Linux and macOS. The wait then goes on.
     */
    private const INTERRUPTED = 4;

    /**
     * The lookups whose process may still be running, which are stopped
     * when PHP shuts down, as a request that ends with an error does not
     * run their destructors.
     *
     * @var null|\WeakMap<ChildLookup, true>
     */
    private static ?\WeakMap $running = null;

    /** @var null|resource */
    private $process = null;

    /** @var null|resource */
    private $output = null;

    private string $read = '';

    /** @var null|array<string> */
    private ?array $addresses = null;

    private bool $failed = false;

    /**
     * Whether this PHP can start and stop a process, which a host can turn
     * off with disable_functions.
     */
    public static function canStart(): bool
    {
        foreach (['proc_open', 'proc_terminate', 'proc_close', 'stream_select'] as $function) {
            if (!function_exists($function)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Starts the process. Where it cannot start, the lookup gives no
     * address.
     *
     * @param array<string> $command the command, with the host name as its
     *   last argument
     */
    public function __construct(array $command)
    {
        $pipes = [];
        set_error_handler(static fn (): bool => true);
        try {
            $process = proc_open(
                $command,
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'w']],
                $pipes
            );
        } finally {
            restore_error_handler();
        }
        if (!is_resource($process)) {
            $this->addresses = [];
            $this->failed = true;

            return;
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        $this->process = $process;
        $this->output = $pipes[1];
        if (self::$running === null) {
            self::$running = new \WeakMap();
            register_shutdown_function(static function (): void {
                $lookups = [];
                foreach (self::$running ?? [] as $lookup => $_) {
                    $lookups[] = $lookup;
                }
                foreach ($lookups as $lookup) {
                    $lookup->stop();
                }
            });
        }
        self::$running[$this] = true;
    }

    /**
     * Whether the process could not start, ended with an error, printed
     * more than MAX_OUTPUT_BYTES, printed no JSON list of addresses, or
     * gave output select could not wait on. The lookup then gives no
     * address.
     */
    public function failed(): bool
    {
        return $this->failed;
    }

    /**
     * Reads the process's output for at most the time given, which may be
     * 0.
     *
     * @return null|array<string> the addresses, or null while the lookup
     *   is still running
     */
    public function poll(int $milliseconds): ?array
    {
        $end = hrtime(true) + max(0, $milliseconds) * 1000000;
        while ($this->addresses === null && $this->output !== null) {
            $left = max(0, $end - hrtime(true));
            $read = [$this->output];
            $write = null;
            $except = null;
            $error = '';
            set_error_handler(static function (int $level, string $message) use (&$error): bool {
                $error = $message;

                return true;
            });
            try {
                $ready = stream_select($read, $write, $except, intdiv($left, 1000000000), intdiv($left % 1000000000, 1000));
            } finally {
                restore_error_handler();
            }
            if ($ready === false) {
                if (!str_contains($error, '[' . self::INTERRUPTED . ']')) {
                    $this->fail();
                    break;
                }
            } elseif ($ready > 0) {
                $chunk = fread($this->output, 8192);
                if (is_string($chunk)) {
                    $this->read .= $chunk;
                }
                if (strlen($this->read) > self::MAX_OUTPUT_BYTES) {
                    $this->fail();
                    break;
                }
                if (feof($this->output)) {
                    $this->finish();
                    break;
                }
            }
            if (hrtime(true) >= $end) {
                break;
            }
        }

        return $this->addresses;
    }

    /**
     * Stops the process where it is still running. The lookup then gives
     * no address.
     */
    public function stop(): void
    {
        if ($this->process !== null) {
            proc_terminate($this->process, 9);
        }
        $this->close();
        if ($this->addresses === null) {
            $this->addresses = [];
        }
    }

    public function __destruct()
    {
        $this->stop();
    }

    /**
     * Takes the addresses from the output of a process that has ended. Any
     * other output, or an exit code other than 0, gives none. The exit code
     * is -1 where the system reaped the process first, as it does where the
     * application ignores SIGCHLD, so the output alone decides then.
     */
    private function finish(): void
    {
        $exitCode = $this->close();
        $decoded = json_decode($this->read, true);
        $this->addresses = [];
        if (($exitCode !== 0 && $exitCode !== -1) || !is_array($decoded) || $decoded !== array_values($decoded)) {
            $this->failed = true;

            return;
        }
        foreach ($decoded as $address) {
            if (!is_string($address)) {
                $this->addresses = [];
                $this->failed = true;

                return;
            }
            $this->addresses[] = $address;
        }
    }

    private function fail(): void
    {
        $this->stop();
        $this->failed = true;
    }

    /**
     * Closes the output and waits for the process to end.
     *
     * @return null|int the process's exit code, or null where there was no
     *   process
     */
    private function close(): ?int
    {
        if ($this->output !== null) {
            fclose($this->output);
            $this->output = null;
        }
        $exitCode = null;
        if ($this->process !== null) {
            $exitCode = proc_close($this->process);
            $this->process = null;
        }
        if (self::$running !== null) {
            unset(self::$running[$this]);
        }

        return $exitCode;
    }
}

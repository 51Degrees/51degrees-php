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

namespace fiftyone\pipeline\devicedetection\tests\classes;

use fiftyone\pipeline\tests\PhpMessage;

// Class to track external processes for Linux only.
class Process
{
    /**
     * How long a server may take to listen, which only ends a hang.
     */
    private const HANG_SECONDS = 180;

    private $pid;
    private $command;

    public function __construct($cl = false)
    {
        if ($cl) {
            $this->command = $cl;
        }
    }

    public function setPid($pid)
    {
        $this->pid = $pid;
    }

    public function getPid()
    {
        return $this->pid;
    }

    public function status()
    {
        $command = 'ps -p ' . $this->pid;
        exec($command, $op);
        return isset($op[1]);
    }

    public function start()
    {
        if ($this->command) {
            $this->runCom();
        }
    }

    /**
     * A port nothing is listening on.
     */
    public static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new \RuntimeException('No port could be opened.');
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    /**
     * Waits until the process, a web server, takes connections on the port,
     * however long it needs to load its data file first.
     *
     * @return bool false where the process ended, or hung, before it did
     */
    public function waitUntilListening(int $port): bool
    {
        $end = hrtime(true) + self::HANG_SECONDS * 1000000000;
        while (hrtime(true) < $end && $this->status()) {
            $connection = PhpMessage::take(static function () use ($port) {
                return stream_socket_client("tcp://localhost:{$port}");
            });
            if ($connection !== false) {
                fclose($connection);

                return true;
            }
            usleep(50000);
        }

        return false;
    }

    public function stop()
    {
        $command = 'kill ' . $this->pid;
        exec($command);
        return $this->status() === false;
    }

    private function runCom()
    {
        $command = 'nohup ' . $this->command . ' 1>/dev/null & echo $!';
        exec($command, $op);
        $this->pid = (int) $op[0];
    }
}

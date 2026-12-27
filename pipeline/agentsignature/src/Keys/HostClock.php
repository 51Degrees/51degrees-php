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

namespace fiftyone\pipeline\agentsignature\Keys;

/**
 * Says which clock hrtime reads on Linux, so that a process can tell
 * whether a time another process kept in a shared cache is on its own clock.
 *
 * That clock counts from when the host started, and every process on the
 * host reads the same one. The kernel makes a random boot ID at each start,
 * so two processes with the same ID read the same clock. Containers on one
 * host share its kernel, and with it both the ID and the clock. A container
 * can be given a time namespace, which moves the clock for the processes in
 * it, so the namespace is part of the ID here.
 */
final class HostClock
{
    private const BOOT_ID_FILE = '/proc/sys/kernel/random/boot_id';

    private const TIME_NAMESPACE_LINK = '/proc/self/ns/time';

    private static bool $read = false;

    private static ?string $id = null;

    /**
     * The ID, or null where the system gives none that this process may
     * read. It is read once and then kept. PHP clears what is kept here at
     * the end of each web request, so there it is read once for each request
     * that needs it.
     */
    public static function id(): ?string
    {
        if (!self::$read) {
            self::$read = true;
            self::$id = PHP_OS_FAMILY === 'Linux' ? self::read() : null;
        }

        return self::$id;
    }

    private static function read(): ?string
    {
        try {
            // PHP warns where the file or the link is missing, or is outside
            // open_basedir. Either is expected on some hosts.
            set_error_handler(static fn (): bool => true);
            try {
                $bootId = file_get_contents(self::BOOT_ID_FILE);
                $namespace = readlink(self::TIME_NAMESPACE_LINK);
            } finally {
                restore_error_handler();
            }
        } catch (\Error $e) {
            // A function that disable_functions names cannot be called.
            return null;
        }
        if ($bootId === false || preg_match('/^[0-9a-f-]{36}$/D', trim($bootId)) !== 1) {
            return null;
        }

        // A kernel with no time namespaces has no link for them.
        return trim($bootId) . ($namespace === false ? '' : ' ' . $namespace);
    }
}

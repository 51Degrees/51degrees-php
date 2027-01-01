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

namespace fiftyone\pipeline\core;

/**
 * Gives the text of an error as the package logs it.
 *
 * @internal Used where a package of the Pipeline logs an error, or another text.
 */
final class ErrorLogText
{
    /**
     * The text once each FlowElement given has been asked in turn, through
     * {@see FlowElement::errorLogText()}. One that throws leaves the text as
     * it was.
     *
     * @param array<\fiftyone\pipeline\core\FlowElement> $flowElements
     */
    public static function from(array $flowElements, string $text, ?FlowData $flowData): string
    {
        foreach ($flowElements as $flowElement) {
            try {
                $text = $flowElement->errorLogText($text, $flowData);
            } catch (\Throwable $e) {
                // The entry is worth more than an error about its text.
            }
        }

        return $text;
    }
}

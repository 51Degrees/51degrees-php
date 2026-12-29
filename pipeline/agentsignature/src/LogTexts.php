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

namespace fiftyone\pipeline\agentsignature;

use fiftyone\pipeline\core\ErrorLogText;
use fiftyone\pipeline\core\FlowData;

/**
 * Makes the texts of an element's log entries, as each FlowElement of the
 * Pipeline gives them through
 * {@see \fiftyone\pipeline\core\FlowElement::errorLogText()}.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/human-confidence.md
 *
 * @internal
 */
final class LogTexts
{
    /** The Flow Data in hand, or null between requests */
    private ?FlowData $flowData = null;

    /** The number of the request in hand, or of the last one */
    private int $request = 0;

    public function begin(FlowData $flowData): void
    {
        $this->flowData = $flowData;
        ++$this->request;
    }

    public function end(): void
    {
        $this->flowData = null;
    }

    /**
     * The number of the request in hand, which tells whether a fetch that
     * an earlier request left unfinished is the one it started.
     */
    public function request(): int
    {
        return $this->request;
    }

    /**
     * The text as the elements of the Pipeline in hand give it, whole, so it
     * comes before Messages::loggable cuts it.
     */
    public function given(string $text): string
    {
        return $this->flowData === null
            ? $text
            : ErrorLogText::from($this->flowData->pipeline->flowElements, $text, $this->flowData);
    }

    /**
     * A text of the request in hand, to log now or once a later request has
     * carried its fetch on.
     */
    public function text(string $text): LogText
    {
        return new LogText($this, $text);
    }
}

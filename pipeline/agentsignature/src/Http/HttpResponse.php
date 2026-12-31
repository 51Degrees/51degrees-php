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
 * The response to a request, or why there was none.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#obtaining-the-key
 */
final class HttpResponse
{
    /** The status, or 0 where no response arrived. */
    public int $status;

    /** @var array<string, array<string>> The values of each header, by name in lower case */
    public array $headers;

    /** The body, or null where it was longer than the limit. */
    public ?string $body;

    /** The address the response came from. */
    public string $url;

    /** Why no response arrived, or null. */
    public ?string $error;

    /**
     * @param array<string, array<string>> $headers
     */
    public function __construct(int $status, array $headers, ?string $body, string $url, ?string $error = null)
    {
        $this->status = $status;
        $this->headers = [];
        foreach ($headers as $name => $values) {
            $this->headers[strtolower((string) $name)] = array_values($values);
        }
        $this->body = $body;
        $this->url = $url;
        $this->error = $error;
    }

    public static function failed(string $url, string $error): self
    {
        return new self(0, [], null, $url, $error);
    }

    /**
     * A header's values joined with a comma and a space, or null where the
     * response does not carry it.
     */
    public function header(string $name): ?string
    {
        $values = $this->headers[strtolower($name)] ?? null;

        return $values === null ? null : implode(', ', $values);
    }

    /**
     * The media type, without its parameters, in lower case.
     */
    public function mediaType(): ?string
    {
        $type = $this->header('content-type');
        if ($type === null) {
            return null;
        }

        return strtolower(trim(explode(';', $type, 2)[0]));
    }

    /**
     * The max-age of Cache-Control in seconds, or null.
     */
    public function maxAge(): ?int
    {
        $control = $this->header('cache-control');
        if ($control !== null &&
            preg_match('~(?:^|[,\s])max-age\s*=\s*"?(\d+)~i', $control, $match) === 1) {
            return (int) min($match[1], PHP_INT_MAX);
        }

        return null;
    }
}

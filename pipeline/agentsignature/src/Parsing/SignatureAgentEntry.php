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

namespace fiftyone\pipeline\agentsignature\Parsing;

use fiftyone\pipeline\agentsignature\Constants;
use fiftyone\pipeline\agentsignature\Keys\AddressCheck;

/**
 * One member of the Signature-Agent header, with the address its keys are
 * fetched from.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#finding-the-agent
 */
final class SignatureAgentEntry
{
    public string $label;

    public string $value;

    public string $type;

    /** Null for a key set carried inline. */
    public ?string $keyUrl;

    /** The key set carried in a data: URI, or null. */
    public ?string $inlineDirectory;

    private function __construct(string $label, string $value, string $type, ?string $keyUrl, ?string $inlineDirectory)
    {
        $this->label = $label;
        $this->value = $value;
        $this->type = $type;
        $this->keyUrl = $keyUrl;
        $this->inlineDirectory = $inlineDirectory;
    }

    /**
     * The members of the header, or null where it cannot be read.
     *
     * @param null|callable(string): (null|array<string, SfMember>) $readDictionary
     *   reads a header as a dictionary, where the caller has a way of its own
     * @return null|array<SignatureAgentEntry>
     */
    public static function parse(string $header, bool $allowLegacyForm, ?callable $readDictionary = null): ?array
    {
        $trimmed = trim($header);
        if ($trimmed !== '' && $trimmed[0] === '"') {
            if (!$allowLegacyForm) {
                return null;
            }
            $item = StructuredFieldParser::parseItem($trimmed);
            $entry = $item === null ? null : self::create('', $item);

            return $entry === null ? null : [$entry];
        }

        $dictionary = $readDictionary === null
            ? StructuredFieldParser::parseDictionary($header)
            : $readDictionary($header);
        if ($dictionary === null) {
            return null;
        }
        $entries = [];
        foreach ($dictionary as $label => $member) {
            if ($member->isInnerList) {
                return null;
            }
            $entry = self::create((string) $label, $member->item);
            if ($entry === null) {
                return null;
            }
            $entries[] = $entry;
        }

        return $entries;
    }

    private static function create(string $label, SfItem $item): ?self
    {
        if (!is_string($item->value)) {
            return null;
        }
        $value = $item->value;
        // A type that is neither a String nor a Token is no type, and only a
        // member with no type at all is a directory.
        $type = $item->hasParameter('type')
            ? $item->stringOrTokenParameter('type')
            : Constants::AGENT_TYPE_DIRECTORY;
        if ($type !== Constants::AGENT_TYPE_DIRECTORY &&
            $type !== Constants::AGENT_TYPE_JWKS_URI &&
            $type !== Constants::AGENT_TYPE_CIMD) {
            return null;
        }

        $scheme = AddressCheck::scheme($value);
        if ($scheme === 'data') {
            if ($type !== Constants::AGENT_TYPE_DIRECTORY) {
                return null;
            }
            $inline = self::decodeDataUri($value);

            return $inline === null ? null : new self($label, $value, $type, null, $inline);
        }
        if ($scheme !== 'https') {
            return null;
        }
        $parts = AddressCheck::parse($value);
        if ($parts === null) {
            return null;
        }

        if ($type === Constants::AGENT_TYPE_DIRECTORY) {
            // A bare origin, so the well known path cannot be turned into a
            // query or a fragment, and no user information.
            $path = $parts['path'] ?? '';
            if (($path !== '' && $path !== '/') ||
                array_key_exists('query', $parts) ||
                array_key_exists('fragment', $parts) ||
                array_key_exists('user', $parts)) {
                return null;
            }
            $keyUrl = AddressCheck::origin($parts) . Constants::DIRECTORY_PATH;
        } else {
            $keyUrl = $value;
        }

        return new self($label, $value, $type, $keyUrl, null);
    }

    private static function decodeDataUri(string $value): ?string
    {
        $comma = strpos($value, ',');
        if ($comma === false) {
            return null;
        }
        $metadata = substr($value, 5, $comma - 5);
        $payload = substr($value, $comma + 1);
        $isBase64 = strlen($metadata) >= 7 &&
            strcasecmp(substr($metadata, -7), ';base64') === 0;
        if ($isBase64) {
            $metadata = substr($metadata, 0, -7);
        }
        // The media type ends the metadata, or a parameter follows it.
        if (strcasecmp(explode(';', $metadata, 2)[0], Constants::DIRECTORY_MEDIA_TYPE) !== 0) {
            return null;
        }
        if ($isBase64) {
            // Padded, and with no spaces, which a URI does not hold and
            // base64_decode leaves out.
            if (strlen($payload) % 4 !== 0 || strpos($payload, ' ') !== false) {
                return null;
            }
            $decoded = base64_decode($payload, true);

            return $decoded === false ? null : $decoded;
        }

        return rawurldecode($payload);
    }
}

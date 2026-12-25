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

namespace fiftyone\pipeline\agentsignature\Parsing;

/**
 * The value of an RFC 8941 Dictionary member, being an Item or an Inner
 * List with its parameters.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md
 */
final class SfMember
{
    public bool $isInnerList;

    public ?SfItem $item;

    /** @var array<SfItem> */
    public array $innerList;

    /** @var array<string, mixed> */
    public array $parameters;

    /**
     * @param array<SfItem> $innerList
     * @param array<string, mixed> $parameters
     */
    private function __construct(bool $isInnerList, ?SfItem $item, array $innerList, array $parameters)
    {
        $this->isInnerList = $isInnerList;
        $this->item = $item;
        $this->innerList = $innerList;
        $this->parameters = $parameters;
    }

    public static function item(SfItem $item): self
    {
        return new self(false, $item, [], $item->parameters);
    }

    /**
     * @param array<SfItem> $items
     * @param array<string, mixed> $parameters
     */
    public static function innerList(array $items, array $parameters): self
    {
        return new self(true, null, $items, $parameters);
    }

    /**
     * The parameter where it is a String, and null otherwise. RFC 9421
     * section 2.3 makes keyid, alg, nonce and tag String values, so a Token
     * there is not read.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9421#section-2.3
     */
    public function stringParameter(string $name): ?string
    {
        $value = $this->parameters[$name] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * The parameter where it is an Integer, and null otherwise.
     */
    public function integerParameter(string $name): ?int
    {
        $value = $this->parameters[$name] ?? null;

        return is_int($value) ? $value : null;
    }

    /**
     * The value where the member is a Byte Sequence, and null otherwise.
     */
    public function bytes(): ?string
    {
        return !$this->isInnerList && $this->item !== null &&
            $this->item->value instanceof SfBytes
            ? $this->item->value->bytes
            : null;
    }
}

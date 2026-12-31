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
 * An RFC 8941 Item, being a bare value and its parameters. A bare value is
 * a string, an integer, a boolean, an SfToken, an SfBytes or an SfDecimal.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md
 */
final class SfItem
{
    /** @var mixed */
    public $value;

    /** @var array<string, mixed> The parameters, in the order they came */
    public array $parameters;

    /**
     * @param mixed $value
     * @param array<string, mixed> $parameters
     */
    public function __construct($value, array $parameters)
    {
        $this->value = $value;
        $this->parameters = $parameters;
    }

    public function hasParameter(string $name): bool
    {
        return array_key_exists($name, $this->parameters);
    }

    /**
     * The parameter where it is a String, and null otherwise. RFC 9421
     * section 2.1.2 has a component's key name the member as a String
     * value, so a Token there is not read.
     *
     * @see https://www.rfc-editor.org/rfc/rfc9421#section-2.1.2
     */
    public function stringParameter(string $name): ?string
    {
        $value = $this->parameters[$name] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * The parameter where it is a String or a Token, as text, and null
     * otherwise. The Signature-Agent member's type is read this way, as the
     * Web Bot Auth examples write it as a Token.
     */
    public function stringOrTokenParameter(string $name): ?string
    {
        $value = $this->parameters[$name] ?? null;
        if ($value instanceof SfToken) {
            return $value->value;
        }

        return is_string($value) ? $value : null;
    }
}

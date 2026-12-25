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

use fiftyone\pipeline\agentsignature\Constants;

/**
 * One signature of a request, being a Signature-Input member and the
 * Signature member with the same label.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#process
 */
final class SignatureCandidate
{
    public string $label;

    /** @var array<SfItem> */
    public array $coveredComponents;

    /** The strict serialization of the Signature-Input member. */
    public string $signatureParams;

    public string $signature;

    public ?int $created;

    public ?int $expires;

    public ?string $keyId;

    public ?string $nonce;

    public ?string $algorithm;

    /** Whether the member carries tag="web-bot-auth" as a String. */
    public bool $webBotAuth;

    /** The tag where it is a String, and null otherwise. */
    public ?string $tag;

    private function __construct(string $label, SfMember $input, string $signature)
    {
        $this->label = $label;
        $this->coveredComponents = $input->innerList;
        $this->signatureParams = StructuredFieldSerializer::member($input);
        $this->signature = $signature;
        $this->created = $input->integerParameter('created');
        $this->expires = $input->integerParameter('expires');
        $this->keyId = $input->stringParameter('keyid');
        $this->nonce = $input->stringParameter('nonce');
        $this->algorithm = $input->stringParameter('alg');
        $tag = $input->parameters['tag'] ?? null;
        $this->tag = is_string($tag) ? $tag : null;
        $this->webBotAuth = $this->tag === Constants::TAG_WEB_BOT_AUTH;
    }

    /**
     * Whether the headers carry a Web Bot Auth signature: a Signature-Input
     * member whose value is an Inner List with tag="web-bot-auth" as a
     * String, whose label is also a Signature member whose value is a Byte
     * Sequence. Whether it checks out does not matter.
     *
     * @param array<string, SfMember> $input
     * @param array<string, SfMember> $signature
     */
    public static function carriesWebBotAuth(array $input, array $signature): bool
    {
        foreach ($input as $label => $member) {
            if ($member->isInnerList &&
                ($member->parameters['tag'] ?? null) === Constants::TAG_WEB_BOT_AUTH &&
                isset($signature[$label]) &&
                $signature[$label]->bytes() !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Pairs one Signature-Input member with the Signature member of the same
     * label, or gives null where the input is not an Inner List or the
     * signature is missing or not a Byte Sequence.
     */
    public static function pair(string $label, SfMember $input, ?SfMember $signature): ?self
    {
        $bytes = $signature === null ? null : $signature->bytes();
        if (!$input->isInnerList || $bytes === null) {
            return null;
        }

        return new self($label, $input, $bytes);
    }

    /**
     * Pairs every Signature-Input member with its Signature member, or
     * gives null where the two headers do not pair up: they hold different
     * numbers of members, a label is missing from Signature, an input is not
     * an Inner List, or a signature is not a Byte Sequence.
     *
     * @param array<string, SfMember> $input
     * @param array<string, SfMember> $signature
     * @return null|array<SignatureCandidate>
     */
    public static function build(array $input, array $signature): ?array
    {
        if (count($input) === 0 || count($input) !== count($signature)) {
            return null;
        }
        $candidates = [];
        foreach ($input as $label => $member) {
            $label = (string) $label;
            if (!$member->isInnerList || !isset($signature[$label])) {
                return null;
            }
            $bytes = $signature[$label]->bytes();
            if ($bytes === null) {
                return null;
            }
            $candidates[] = new self($label, $member, $bytes);
        }

        return $candidates;
    }
}

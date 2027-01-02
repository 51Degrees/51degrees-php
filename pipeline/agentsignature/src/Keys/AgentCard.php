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

namespace fiftyone\pipeline\agentsignature\Keys;

/**
 * An agent card, in which an agent says who it is and where its keys are.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#the-agent-card-and-registries
 */
final class AgentCard
{
    public string $clientId;
    public ?string $clientName = null;
    public ?string $clientUri = null;
    /** @var array<string> */
    public array $contacts = [];
    public ?string $jwksUri = null;
    public ?KeyDirectory $jwks = null;
    public ?string $productToken = null;
    public ?string $purpose = null;
    public ?string $trigger = null;
    public ?string $expectedUserAgent = null;
    /** The card document as fetched. */
    public string $json = '';

    private function __construct(string $clientId)
    {
        $this->clientId = $clientId;
    }

    /**
     * The card, or null where it is refused: client_id missing or not the
     * address the card was fetched from, or a jwks, whatever it holds, given
     * as well as a jwks_uri.
     */
    public static function parse(string $json, string $cardUrl): ?self
    {
        $root = Json::object($json);
        if ($root === null) {
            return null;
        }
        $clientId = Json::string($root, 'client_id');
        if ($clientId === null || $clientId === '' || $clientId !== $cardUrl) {
            return null;
        }
        $jwksUri = Json::string($root, 'jwks_uri');
        $jwksObject = Json::child($root, 'jwks');
        if ($jwksUri !== null && $jwksUri !== '' && array_key_exists('jwks', $root)) {
            return null;
        }
        $jwks = null;
        if ($jwksObject !== null) {
            $jwks = KeyDirectory::fromObject($jwksObject);
            if ($jwks === null) {
                return null;
            }
        }
        $card = new self($clientId);
        $card->json = $json;
        $card->clientName = Json::string($root, 'client_name');
        $card->clientUri = Json::string($root, 'client_uri');
        $card->jwksUri = $jwksUri;
        $card->jwks = $jwks;
        foreach (Json::list($root, 'contacts') ?? [] as $contact) {
            if (is_string($contact)) {
                $card->contacts[] = $contact;
            }
        }
        $webBotAuth = Json::child($root, 'web_bot_auth');
        if ($webBotAuth !== null) {
            $card->productToken = Json::string($webBotAuth, 'rfc9309-product-token');
            $card->purpose = Json::string($webBotAuth, 'purpose');
            $card->trigger = Json::string($webBotAuth, 'trigger');
            $card->expectedUserAgent = Json::string($webBotAuth, 'expected-user-agent');
        }

        return $card;
    }
}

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

namespace fiftyone\pipeline\cloudrequestengine;

use fiftyone\pipeline\core\AspectPropertyValue;
use fiftyone\pipeline\core\FlowData;
use fiftyone\pipeline\core\LicenseKey;

/**
 * Finds the sealed Human Confidence result a request carries, and holds the
 * names and values the package uses for one.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/human-confidence.md#when-humanconfidence-arrives-sealed
 *
 * @internal Used by the Cloud Request Engine and the derived cloud engine.
 */
final class SealedHumanConfidence
{
    /** Written in place of a withheld value. */
    public const WITHHELD = '[withheld]';

    /**
     * The fewest characters in a row from a withheld or hidden value that
     * are taken as part of it in a message.
     */
    private const PART_LENGTH = 12;

    /** Logged in place of an error's message that can't be read for the values. */
    public const MESSAGE_NOT_LOGGED = "The message of this error isn't logged, as it could not be read.";

    /** @var null|array{0: array{0: array<string>, 1: array<string>}, 1: HiddenText} */
    private static ?array $lastHiddenText = null;

    /** The Evidence that carries the sealed result. */
    public const EVIDENCE = 'query.humanconfidence';

    /**
     * The Evidence that holds the page id the package issued to the page,
     * under which it keeps the transaction it issued for that page.
     */
    public const PAGE_EVIDENCE = 'query.' . HumanConfidencePage::PARAMETER;

    /** The name the call sends the sealed result under. */
    public const FIELD = 'humanconfidence';

    /**
     * The name of the page id once its prefix is removed. It is the
     * package's own, so it is left out of the call.
     */
    public const PAGE_FIELD = HumanConfidencePage::PARAMETER;

    /** The name the call sends the kept transaction under. */
    public const TRANSACTION_FIELD = 'transaction';

    /**
     * The names under which a call can carry a transaction, being its name
     * and the older name for the same value. Only the one the package kept
     * goes in a call that carries a sealed result.
     */
    public const TRANSACTION_FIELDS = ['transaction', 'challenge'];

    /**
     * The Properties a call that holds the sealed result names, so the
     * response gives the Value and its source.
     */
    public const REQUESTED_PROPERTIES = [
        'derived.HumanConfidence',
        'derived.HumanConfidenceSource',
    ];

    /** The Data Key of the Element Data that holds the two Properties. */
    public const DATA_KEY = 'derived';

    /** The Property that holds the Value. */
    public const VALUE_PROPERTY = 'humanconfidence';

    /** The Property that says how the Value was worked out. */
    public const SOURCE_PROPERTY = 'humanconfidencesource';

    /** The suffix of the member that gives why a Property has no value. */
    public const NULL_REASON_SUFFIX = 'nullreason';

    /** The sources a redeemed sealed result gives, as the response holds them. */
    public const SOURCES = ['Passive', 'Active'];

    /** The Value wherever the sealed result was not redeemed. */
    public const NOT_REDEEMED = 'Medium';

    /**
     * Why HumanConfidenceSource has no value where nothing in the Pipeline
     * redeems the sealed result, as where it has no Cloud Request Engine,
     * or has one that has not run for the Flow Data. Each message is the
     * specification's, word for word, and the same in every language.
     */
    public const MESSAGE_NOTHING_REDEEMS =
        'No value: nothing in the Pipeline redeems the sealed result. Add a Cloud Request Engine with a License Key valid for Human Confidence, as the package documentation shows.';

    /**
     * Why HumanConfidenceSource has no value where the Cloud Request Engine
     * has no License Key.
     */
    public const MESSAGE_NO_LICENSE_KEY =
        'No value: the Cloud Request Engine has no License Key. Give it a License Key valid for Human Confidence.';

    /**
     * Why HumanConfidenceSource has no value where the package holds no
     * transaction for the page the request came from.
     */
    public const MESSAGE_NO_TRANSACTION =
        'No value: no transaction is kept for this page. Send the sealed result once, with its page id, to the server that served the page.';

    /**
     * Why HumanConfidenceSource has no value where the Cloud Request Engine
     * made no request because it is in a recovery period. This Cloud
     * Request Engine has no recovery period, so it never gives this
     * message. It is held here with the others so the list is whole.
     */
    public const MESSAGE_NO_REQUEST =
        'No value: the Cloud Request Engine made no request, because it is in a recovery period. Try again later.';

    /**
     * Why HumanConfidenceSource has no value where the request failed or
     * did not complete within TimeoutSeconds.
     */
    public const MESSAGE_REQUEST_FAILED =
        'No value: the request to the remote server failed or timed out. Check the connection to the remote server and try again.';

    /**
     * Why HumanConfidenceSource has no value where the response's errors
     * say the credential does not cover HumanConfidence.
     */
    public const MESSAGE_NOT_COVERED =
        'No value: the License Key does not cover HumanConfidence. Use a License Key valid for Human Confidence.';

    /**
     * Why HumanConfidenceSource has no value where the response has no
     * derived member, or one with no humanconfidence.
     */
    public const MESSAGE_NO_VALUE =
        'No value: the remote server returned no HumanConfidence. Check that the cloud endpoint supports Human Confidence.';

    /**
     * Why HumanConfidenceSource has no value where the response's
     * humanconfidence is null or not High, Medium, or Low.
     */
    public const MESSAGE_NOT_A_LEVEL =
        'No value: the remote server returned a HumanConfidence this package does not know. Update the package.';

    /**
     * Why HumanConfidenceSource has no value where the response's
     * humanconfidencesource is not Passive or Active, and gives no reason.
     */
    public const MESSAGE_NOT_A_SOURCE =
        'No value: the remote server returned a HumanConfidenceSource this package does not know. Update the package.';

    /** The only Values a redeemed sealed result gives. */
    public const LEVELS = ['High', 'Medium', 'Low'];

    /**
     * The Values HumanConfidence can have. The package gives
     * no other text as HumanConfidence.
     */
    public const VALUES = ['High', 'Medium', 'Low', 'Unknown'];

    /**
     * Matches text that is empty or only white space, as .NET's
     * String.IsNullOrWhiteSpace, which the cloud service uses, sees it:
     * the Unicode space, line and paragraph separators, U+0009 to U+000D,
     * and U+0085.
     */
    private const BLANK = '/^[\p{Z}\x{0009}-\x{000D}\x{0085}]*\z/u';

    /**
     * The sealed result the request carries, or null where its Evidence
     * holds no `query.humanconfidence` or holds one that is blank.
     */
    public static function in(FlowData $flowData): ?string
    {
        $value = self::evidence($flowData, self::EVIDENCE);

        return self::isBlank($value) ? null : $value;
    }

    /**
     * Whether a humanconfidence value is empty or only white space, as the
     * cloud service decides it, and so carries no sealed result. Text that
     * isn't valid UTF-8 is not blank.
     */
    public static function isBlank(string $value): bool
    {
        return preg_match(self::BLANK, $value) === 1;
    }

    /**
     * Whether the request's Evidence holds a humanconfidence that isn't
     * blank under a key other than query.humanconfidence, such as a header,
     * a cookie, a server value, or a key with no prefix. Only
     * query.humanconfidence carries a sealed result, so such a value is
     * never redeemed.
     */
    public static function elsewhereIn(FlowData $flowData): bool
    {
        if (!(new \ReflectionProperty(FlowData::class, 'evidence'))->isInitialized($flowData)) {
            return false;
        }
        foreach ($flowData->evidence->getAllIncludingUnaccepted() as $key => $value) {
            $parts = explode('.', (string) $key, 2);
            if (
                strcasecmp((string) end($parts), self::FIELD) === 0 &&
                strcasecmp((string) $key, self::EVIDENCE) !== 0 &&
                is_scalar($value) &&
                !self::isBlank((string) $value)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every humanconfidence, transaction, and challenge the request's
     * Evidence holds that isn't blank, under any key and in any letter case,
     * each value of a list included.
     *
     * @return array<string>
     */
    public static function valuesIn(FlowData $flowData): array
    {
        if (!(new \ReflectionProperty(FlowData::class, 'evidence'))->isInitialized($flowData)) {
            return [];
        }

        return self::valuesUnder($flowData->evidence->getAllIncludingUnaccepted());
    }

    /**
     * The values that {@see SealedHumanConfidence::valuesIn()} gives, of the
     * Evidence keys and values given.
     *
     * @param array<string, mixed> $evidence
     * @return array<string>
     */
    public static function valuesUnder(array $evidence): array
    {
        $values = [];
        foreach ($evidence as $key => $value) {
            $parts = explode('.', (string) $key, 2);
            $field = (string) end($parts);
            if (strcasecmp($field, self::FIELD) !== 0 && !self::isTransactionField($field)) {
                continue;
            }
            $list = [$value];
            array_walk_recursive($list, static function ($each) use (&$values): void {
                if (is_scalar($each) && !self::isBlank((string) $each)) {
                    $values[] = (string) $each;
                }
            });
        }

        return array_values(array_unique($values));
    }

    /**
     * The JSON answer with the values left out of every null reason in it, at
     * any depth. {@see HiddenText::hideInMembers()} says what can happen to the
     * rest of the answer.
     */
    public static function hideInNullReasons(string $json, HiddenText $hidden): string
    {
        return $hidden->hideInMembers($json, self::NULL_REASON_SUFFIX);
    }

    /**
     * What leaves the values, and the License Keys, out of a text. The last
     * one made is given again for the same values.
     *
     * @param array<string> $values
     * @param array<string> $licenseKeys
     */
    public static function hiddenText(array $values, array $licenseKeys = []): HiddenText
    {
        $of = [];
        foreach ([$values, $licenseKeys] as $each) {
            $each = array_unique(array_filter($each, static fn (string $value): bool => trim($value) !== ''));
            // In one order, so the same values are the same whatever their order.
            sort($each, SORT_STRING);
            $of[] = $each;
        }
        [, $licenseKeys] = $of;
        if (self::$lastHiddenText === null || self::$lastHiddenText[0] !== $of) {
            self::$lastHiddenText = [$of, new HiddenText(
                $licenseKeys,
                $of[0],
                self::WITHHELD,
                self::PART_LENGTH,
                // Mostly asterisks, so these are hidden only whole.
                array_map([LicenseKey::class, 'mask'], $licenseKeys)
            )];
        }

        return self::$lastHiddenText[1];
    }

    /**
     * The page id the request carries, or null where it carries none.
     */
    public static function pageIn(FlowData $flowData): ?string
    {
        $value = self::evidence($flowData, self::PAGE_EVIDENCE);

        return $value === '' ? null : $value;
    }

    /**
     * HumanConfidence and HumanConfidenceSource for a response to a call
     * that carried the sealed result. Where it redeemed, they are the
     * response's `derived.humanconfidence` and
     * `derived.humanconfidencesource`, as it gives them. Otherwise they are
     * Medium and no value, with the response's null reason for
     * `humanconfidencesource` where it holds one, and the package's own
     * message for the case otherwise.
     *
     * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/human-confidence.md#where-the-sealed-result-is-not-redeemed
     *
     * @return array<string, AspectPropertyValue> The two Properties, keyed
     *   by lower case name
     */
    public static function redeemedFrom(?string $response): array
    {
        $json = json_decode((string) $response, true);
        if (!is_array($json)) {
            return self::notRedeemed(self::MESSAGE_NO_VALUE);
        }
        $json = array_change_key_case($json);
        foreach ((array) ($json['errors'] ?? []) as $error) {
            if (is_string($error) && stripos($error, 'humanconfidence') !== false) {
                return self::notRedeemed(self::MESSAGE_NOT_COVERED);
            }
        }
        $derived = $json[self::DATA_KEY] ?? null;
        if (!is_array($derived)) {
            return self::notRedeemed(self::MESSAGE_NO_VALUE);
        }
        $derived = array_change_key_case($derived);
        if (!array_key_exists(self::VALUE_PROPERTY, $derived)) {
            return self::notRedeemed(self::MESSAGE_NO_VALUE);
        }
        $source = $derived[self::SOURCE_PROPERTY] ?? null;
        $nullReason = $derived[self::SOURCE_PROPERTY . self::NULL_REASON_SUFFIX] ?? null;
        if (
            array_key_exists(self::SOURCE_PROPERTY, $derived) &&
            $source === null &&
            is_string($nullReason) &&
            $nullReason !== ''
        ) {
            return self::notRedeemed($nullReason);
        }
        $value = $derived[self::VALUE_PROPERTY];
        if (!is_string($value) || !in_array($value, self::LEVELS, true)) {
            return self::notRedeemed(self::MESSAGE_NOT_A_LEVEL);
        }
        if (!is_string($source) || !in_array($source, self::SOURCES, true)) {
            return self::notRedeemed(self::MESSAGE_NOT_A_SOURCE);
        }

        return [
            self::VALUE_PROPERTY => new AspectPropertyValue(null, $value),
            self::SOURCE_PROPERTY => new AspectPropertyValue(null, $source),
        ];
    }

    /**
     * HumanConfidence and HumanConfidenceSource where the sealed result was
     * not redeemed: Medium, and no value with the message given.
     *
     * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/human-confidence.md#where-the-sealed-result-is-not-redeemed
     *
     * @return array<string, AspectPropertyValue> The two Properties, keyed
     *   by lower case name
     */
    public static function notRedeemed(string $message): array
    {
        return [
            self::VALUE_PROPERTY => new AspectPropertyValue(null, self::NOT_REDEEMED),
            self::SOURCE_PROPERTY => new AspectPropertyValue($message),
        ];
    }

    /**
     * Whether a field of the call, named without its prefix, is a
     * transaction under either name, in any letter case.
     */
    public static function isTransactionField(string $name): bool
    {
        return in_array(strtolower($name), self::TRANSACTION_FIELDS, true);
    }

    /**
     * An Evidence value as text, matching the key in any letter case and
     * whether or not an element accepts it, or an empty string.
     */
    private static function evidence(FlowData $flowData, string $key): string
    {
        // A FlowData made without its constructor, as a test double is,
        // holds no Evidence.
        if (!(new \ReflectionProperty(FlowData::class, 'evidence'))->isInitialized($flowData)) {
            return '';
        }
        foreach ($flowData->evidence->getAllIncludingUnaccepted() as $name => $value) {
            if (strcasecmp((string) $name, $key) === 0 && is_string($value)) {
                return $value;
            }
        }

        return '';
    }
}

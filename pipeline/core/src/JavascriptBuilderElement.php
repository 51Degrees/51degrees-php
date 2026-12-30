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

namespace fiftyone\pipeline\core;

use JShrink\Minifier;

/**
 * The JavaScriptBuilder aggregates JavaScript properties
 * from FlowElements in the Pipeline. This JavaScript also (when needed)
 * generates a fetch request to retrieve additional properties
 * populated with data from the client side
 * It depends on the JSON Bundler element (both are automatically
 * added to a Pipeline unless specifically removed) for its list of properties.
 * The results of the JSON Bundler should also be used in a user-specified
 * endpoint which retrieves the JSON from the client side.
 * The JavaScriptBuilder is constructed with a url for this endpoint.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/javascript-builder.md
 */
class JavascriptBuilderElement extends FlowElement
{
    /**
     * Evidence keys the rendered script is not configured with. The script
     * appends both to its own request itself, so naming them here as well
     * would put the session id into the record the script keeps of a
     * request's inputs. That record decides whether a later page view in the
     * same tab can be served from the cached response, and a session id
     * changes on every page view, so a record holding one could never match.
     * The .NET builder, the reference for this behaviour, excludes the same
     * two.
     *
     * A sealed Human Confidence result must never be in the script, so
     * query.humanconfidence is left out too, with query.humanconfidencepage,
     * the page id sent with it, which only the Cloud Request Engine uses.
     *
     * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/features/human-confidence.md#what-a-package-never-exposes
     */
    private const EXCLUDED_PARAMETERS = [
        'query.session-id',
        'query.sequence',
        'query.humanconfidence',
        'query.humanconfidencepage'
    ];

    /**
     * Names the object cannot have, in the groups the specification lists.
     * - The reserved words, including those reserved only in strict mode and
     *   the literals null, true and false.
     * - eval and arguments, which strict mode code cannot declare.
     * - Infinity, NaN and undefined, and the Window properties a top level
     *   var cannot replace, so the object would never be created.
     * - location, because a top level var of that name navigates the page
     *   away.
     * - fiftyoneDegreesManager, the constructor the script itself defines.
     */
    private const RESERVED_WORDS = [
        'await', 'break', 'case', 'catch', 'class', 'const', 'continue',
        'debugger', 'default', 'delete', 'do', 'else', 'enum', 'export',
        'extends', 'false', 'finally', 'for', 'function', 'if', 'implements',
        'import', 'in', 'instanceof', 'interface', 'let', 'new', 'null',
        'package', 'private', 'protected', 'public', 'return', 'static',
        'super', 'switch', 'this', 'throw', 'true', 'try', 'typeof', 'var',
        'void', 'while', 'with', 'yield',
        'Infinity', 'NaN', 'undefined',
        'eval', 'arguments',
        'window', 'document', 'top', 'name', 'status', 'history',
        'navigator', 'closed', 'location', 'frameElement', 'isSecureContext',
        'crossOriginIsolated', 'trustedTypes', 'crypto', 'indexedDB',
        'localStorage', 'sessionStorage', 'caches', 'cookieStore',
        'speechSynthesis', 'styleMedia', 'crashReport', 'credentialless',
        'customElements', 'documentPictureInPicture', 'fence', 'launchQueue',
        'originAgentCluster',
        'fiftyoneDegreesManager'
    ];

    /**
     * The sequence the script is rendered with when the evidence holds no
     * usable value.
     */
    private const DEFAULT_SEQUENCE = 1;

    /**
     * The Evidence keys the element accepts, in lower case, as the Accepted
     * Evidence section of its specification lists them.
     */
    private const ACCEPTED_EVIDENCE = [
        'header.host',
        'header.protocol',
        Constants::EVIDENCE_OBJECT_NAME,
        Constants::EVIDENCE_ENABLE_COOKIES,
    ];

    /**
     * The largest sequence the SequenceElement counts from, so that adding
     * one stays within a 32 bit signed integer.
     */
    public const MAX_SEQUENCE = 2147483646;

    /**
     * The largest sequence rendered into the script, which is the largest
     * the SequenceElement gives.
     */
    private const MAX_RENDERED_SEQUENCE = self::MAX_SEQUENCE + 1;

    /**
     * The default of each setting the constructor reads, used where the
     * settings leave it out or give null. A null protocol or host is taken
     * from the request's Evidence.
     *
     * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/reference-implementation-notes.md#builders
     */
    public const DEFAULTS = [
        'objName' => 'fod',
        'protocol' => null,
        'host' => null,
        'endpoint' => '',
        'enableCookies' => true,
        'minify' => true,
    ];

    /**
     * @var array<string, mixed>
     */
    public array $settings;
    public bool $minify;
    public string $dataKey = 'javascriptbuilder';

    /**
     * The JavaScript the element writes.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $properties = [
        'javascript' => ['name' => 'javascript', 'type' => 'string'],
    ];

    /**
     * Set once a callback URL that is not valid has been logged, because a
     * misconfigured element would otherwise log on every request.
     */
    private bool $invalidUrlLogged = false;

    /**
     * The template's values that change from request to request, each with
     * the token the template is minified with in its place. A token is
     * treated by JShrink as the value it stands for is: an object for the
     * two JSON values, which JShrink leaves as json_encode writes them, and
     * a name for the rest, which are a name, a number or text inside quotes.
     * So writing the values over the tokens in the minified template gives
     * what JShrink gives for the whole script.
     */
    private const MINIFY_TOKENS = [
        '_jsonObject' => '{_51DegreesMinifyJson_}',
        '_parameters' => '{_51DegreesMinifyParameters_}',
        '_sessionId' => '_51DegreesMinifySessionId_',
        '_sequence' => '_51DegreesMinifySequence_',
        '_objName' => '_51DegreesMinifyObjectName_',
        '_url' => '_51DegreesMinifyUrl_',
    ];

    /**
     * The template's choices the minified template is kept for. Each is
     * true or false, so at most 32 minified templates are kept. The template
     * also opens sections on _userPrompt, which this builder never sets, so
     * those sections are always left out. _userPrompt joins this list on
     * the day the builder sets it.
     */
    private const MINIFY_CHOICES = [
        '_updateEnabled', '_enableCookies', '_supportsFetch',
        '_supportsPromises', '_hasDelayedProperties',
    ];

    /**
     * The template minified with the tokens of MINIFY_TOKENS in place of the
     * values, for each set of the template's choices met so far. JShrink
     * takes tens of milliseconds for the whole script, and the values are a
     * small part of it, so the template is minified once for each set of
     * choices rather than on every request. The minified templates are kept
     * for the life of this builder. So a process that keeps its Pipeline
     * between requests minifies the template once for each set of choices,
     * and only it gains. A Pipeline built for every request, as the cloud
     * Device Detection web example builds it, minifies the whole template in
     * each of those requests, as it did before the templates were kept.
     *
     * @var array<string, string>
     */
    private array $minifiedTemplates = [];

    /**
     * @param array<string, mixed> $settings 'objName' is the name of the
     * client side object, 'fod' when absent or null. The page request can
     * ask for a different name with the 'query.fod-js-object-name' evidence.
     * A name must be a JavaScript identifier (ASCII letters, digits, '_' and
     * '$', not starting with a digit) and not a reserved word. An invalid
     * 'objName', the empty string included, throws an \InvalidArgumentException, and an invalid
     * requested name is ignored with a warning logged. 'protocol', when set,
     * must be http or https in any case of its ASCII letters, or the
     * constructor throws an \InvalidArgumentException. Left out, the
     * 'header.protocol' evidence is used, or https when there is none. The
     * default of each setting is in DEFAULTS.
     * @throws \InvalidArgumentException when 'objName' is not a valid name
     *   or 'protocol' is not http or https
     */
    public function __construct(array $settings = [])
    {
        $objName = $settings['objName'] ?? self::DEFAULTS['objName'];
        if (!self::isValidObjectName($objName)) {
            throw new \InvalidArgumentException(
                "The JavaScript builder's objName setting must be a " .
                "JavaScript identifier (ASCII letters, digits, '_' and '$', " .
                'not starting with a digit) and not a reserved word.'
            );
        }

        // A protocol given here is used for every request, so one the script
        // cannot send its request with is refused now rather than logged on
        // the first request.
        $protocol = $settings['protocol'] ?? self::DEFAULTS['protocol'];
        if ($protocol !== null && $protocol !== '' &&
            !CallbackUrl::isScheme($protocol)) {
            throw new \InvalidArgumentException(
                "The JavaScript builder's protocol setting must be http or " .
                'https.'
            );
        }

        $this->settings = [
            '_objName' => $objName,
            '_protocol' => $protocol,
            '_host' => $settings['host'] ?? self::DEFAULTS['host'],
            '_endpoint' => $settings['endpoint'] ?? self::DEFAULTS['endpoint'],
            '_enableCookies' => $settings['enableCookies'] ?? self::DEFAULTS['enableCookies']
        ];

        $this->minify = $settings['minify'] ?? self::DEFAULTS['minify'];

        parent::__construct();
    }

    /**
     * Whether a name can be used as the client side object's name. The name
     * is written into the script as a variable name, a session storage key
     * and a property name, all without any escaping, so a name that is not
     * a plain JavaScript identifier would break the script or change what it
     * does.
     *
     * @param mixed $name
     */
    public static function isValidObjectName($name): bool
    {
        return is_string($name) &&
            preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*$/D', $name) === 1 &&
            !in_array($name, self::RESERVED_WORDS, true);
    }

    /**
     * A sequence as a whole number, or a string of the digits 0 to 9 only,
     * from 1 up to $max, or null when the value cannot be used as one. A
     * sign or white space gives null. So does 0, which the SequenceElement
     * then counts as absent, giving 1 as a sequence of 0 does.
     *
     * @param mixed $value The query.sequence evidence, or null
     * @param int $max The largest usable sequence
     */
    public static function parseSequence($value, int $max = self::MAX_SEQUENCE): ?int
    {
        if (is_int($value)) {
            return $value >= 1 && $value <= $max ? $value : null;
        }

        if (!is_string($value) || preg_match('/^[0-9]+$/D', $value) !== 1) {
            return null;
        }

        // The range is checked on the digits, because casting a number that
        // is too large gives the largest integer rather than failing. Every
        // leading zero is dropped first, so no digits left means zero.
        $digits = ltrim($value, '0');
        $maxDigits = (string) $max;
        if ($digits === '' || strlen($digits) > strlen($maxDigits) ||
            (strlen($digits) === strlen($maxDigits) && strcmp($digits, $maxDigits) > 0)) {
            return null;
        }

        return (int) $digits;
    }

    /**
     * The sequence to render into the script.
     *
     * The template writes the sequence as bare code (var sequence = ...;), so
     * anything other than a whole number would stop the script parsing, or
     * change what it does. The value is the SequenceElement's sequence when
     * parseSequence can use it, up to the largest sequence the
     * SequenceElement gives, and 1 otherwise, because the script counts its
     * own requests up from this number and cannot use zero or a negative one.
     *
     * @param mixed $value The SequenceElement's sequence, or null
     */
    public static function getSequence($value): int
    {
        return self::parseSequence($value, self::MAX_RENDERED_SEQUENCE) ??
            self::DEFAULT_SEQUENCE;
    }

    /**
     * The SequenceElement's Element Data, or null when the pipeline has no
     * SequenceElement.
     */
    private static function sequenceData(FlowData $flowData): ?ElementData
    {
        try {
            return $flowData->get('sequence');
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * The session id to render into the script.
     *
     * The template writes the session id inside quotes without any escaping,
     * so a session id that is not 1 to 64 ASCII letters, digits and hyphens
     * is rendered as an empty string, as the pipeline specification says.
     *
     * @param mixed $value The SequenceElement's session id, or null
     */
    public static function getSessionId($value): string
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9-]{1,64}$/D', $value) === 1
            ? $value : '';
    }

    /**
     * The JavaScriptBuilder accepts the four Evidence keys its
     * specification names, being the host and protocol headers for the
     * callback URL and the two query values that choose the script's object
     * name and whether it writes cookies, and no other query key. The Flow
     * Data keeps the other query keys, see Pipeline::keepsEvidenceKey().
     *
     * The filter gives both headers for the Vary header of a client side
     * response, which names them whether or not the request has them.
     *
     * @see https://github.com/51Degrees/specifications/blob/4f84037bbbeaa2253681e3f3c0b913b42c244755/pipeline-specification/pipeline-elements/javascript-builder.md#accepted-evidence
     * @see https://github.com/51Degrees/specifications/blob/4f84037bbbeaa2253681e3f3c0b913b42c244755/pipeline-specification/features/advertize-accepted-evidence.md#vary-header
     */
    public function getEvidenceKeyFilter(): EvidenceKeyFilter
    {
        $filter = new EvidenceKeyFilter();

        $filter->filterEvidenceKey = static function (string $key): bool {
            return in_array($key, self::ACCEPTED_EVIDENCE, true);
        };
        $filter->setVaryKeys(['header.host', 'header.protocol']);

        return $filter;
    }

    /**
     * The JavaScriptBundler collects client side javascript to serve.
     */
    public function processInternal(FlowData $flowData): void
    {
        $vars = [];

        foreach ($this->settings as $key => $value) {
            $vars[$key] = $value;
        }

        $vars['_jsonObject'] = JsonBundlerElement::encode($flowData->jsonbundler->json);

        // Generate URL and autoUpdate params
        $protocol = $this->settings['_protocol'];
        $host = $this->settings['_host'];

        if ($protocol === null || trim($protocol) === '') {
            // Check if protocol is provided in evidence
            if ($flowData->evidence->get('header.protocol')) {
                $protocol = $flowData->evidence->get('header.protocol');
            }
        }

        if ($protocol === null || trim($protocol) === '') {
            $protocol = 'https';
        }

        if ($host === null || trim($host) === '') {
            // Check if host is provided in evidence
            if ($flowData->evidence->get('header.host')) {
                $host = $flowData->evidence->get('header.host');
            }
        }

        $vars['_host'] = $host;
        $vars['_protocol'] = $protocol;

        // The URL is the protocol, the host and the endpoint, and
        // CallbackUrl checks it. It carries no query string. The parameters,
        // the session id and the sequence all go in the request body, and a
        // web request's query string wins over its body when the evidence is
        // read back, so values rendered here would override the newer values
        // the script puts in the body.
        $url = CallbackUrl::of(
            $vars['_protocol'],
            $vars['_host'],
            $vars['_endpoint']
        );
        if ($url !== null && !$url->valid && !$this->invalidUrlLogged) {
            $this->invalidUrlLogged = true;
            $flowData->pipeline->log(
                'error',
                'The generated URL ' . self::quotedForLog(
                    ErrorLogText::from($flowData->pipeline->flowElements, $url->url, $flowData)
                ) .
                ' is not valid, so the JavaScript has no callback URL. ' .
                "Check the JavaScript builder's protocol, host and " .
                'endpoint, and the protocol and host evidence. ' .
                'This is reported once.'
            );
        }

        if ($url !== null && $url->valid) {
            $vars['_url'] = $url->url;
            $vars['_updateEnabled'] = true;
        } else {
            $vars['_updateEnabled'] = false;
        }

        // Use results from device detection if available to determine
        // if the browser fully supports promises and supports fetch, as the
        // .NET builder does. Without them the script creates no promise and
        // uses XMLHttpRequest.
        $vars['_supportsPromises'] = $this->deviceValueIs($flowData, 'promise', 'Full');
        $vars['_supportsFetch'] = $this->deviceValueIs($flowData, 'fetch', true);

        // Check if any delayedproperties exist in the json
        $vars['_hasDelayedProperties'] = strpos($vars['_jsonObject'], 'delayexecution') !== false;
        // Both come from the SequenceElement's Element Data, and without a
        // SequenceElement the session id is empty and the sequence is 1. Both
        // are written into the script, so each always has a safe value. The
        // session id is written inside quotes and is empty when absent or not
        // safe, and the sequence is written as bare code, so it is always a
        // positive number.
        $sequence = self::sequenceData($flowData);
        $vars['_sessionId'] = $sequence === null
            ? '' : self::getSessionId($sequence->get('session-id'));
        $vars['_sequence'] = $sequence === null
            ? self::DEFAULT_SEQUENCE : self::getSequence($sequence->get('sequence'));

        $enableCookies = $flowData->evidence->get(Constants::EVIDENCE_ENABLE_COOKIES);
        if (is_scalar($enableCookies)) {
            $vars['_enableCookies'] = strtolower((string) $enableCookies) === 'true';
        }

        // The page request can ask for a different object name. A name that
        // is not a valid identifier is ignored, and the configured name is
        // used, because it would be written into the script as given. The
        // requested text is left out of the warning so that it cannot reach
        // the log either.
        $requestedName = $flowData->evidence->get(Constants::EVIDENCE_OBJECT_NAME);
        if ($requestedName !== null) {
            if (self::isValidObjectName($requestedName)) {
                $vars['_objName'] = $requestedName;
            } else {
                $flowData->pipeline->log(
                    'warning',
                    'The requested JavaScript object name (' .
                    Constants::EVIDENCE_OBJECT_NAME . ') is not a valid ' .
                    "JavaScript identifier, so the configured name '" .
                    $this->settings['_objName'] . "' is used."
                );
            }
        }

        $vars['_parameters'] = json_encode(
            (object) $this->getParameters($flowData->evidence->getAllAccepted())
        );

        $output = $this->minify
            ? $this->renderMinified($vars)
            : self::render($vars);

        $data = new ElementDataDictionary($this, ['javascript' => $output]);

        $flowData->setElementData($data);
    }

    /**
     * The script rendered from the template with the values given.
     *
     * @param array<string, mixed> $vars
     */
    private static function render(array $vars): string
    {
        return (new \Mustache_Engine())->render(
            file_get_contents(__DIR__ . '/../javascript-templates/JavaScriptResource.mustache'),
            $vars
        );
    }

    /**
     * The script minified by JShrink. The template is minified with tokens
     * in place of the values that change from request to request, once for
     * each set of the template's choices, and the values are then written
     * over the tokens, written as the template writes them. The result is
     * what JShrink gives for the whole script, as
     * JavaScriptBuilderMinifyChoicesTests checks.
     *
     * @param array<string, mixed> $vars
     */
    private function renderMinified(array $vars): string
    {
        $key = '';
        foreach (self::MINIFY_CHOICES as $choice) {
            $key .= empty($vars[$choice]) ? '0' : '1';
        }

        if (!isset($this->minifiedTemplates[$key])) {
            $this->minifiedTemplates[$key] = Minifier::minify(
                self::render(array_merge($vars, self::MINIFY_TOKENS))
            );
        }

        $values = [];
        foreach (self::MINIFY_TOKENS as $name => $token) {
            $values[$token] = (string) ($vars[$name] ?? '');
        }

        // The template writes the object name as {{_objName}}, which
        // Mustache escapes, so the same escaping is written here. The name
        // is checked by isValidObjectName, so no name the element accepts
        // reaches this line with anything to escape, and the minified and
        // plain scripts stay the same if that check ever widens.
        $values[self::MINIFY_TOKENS['_objName']] = htmlspecialchars(
            $values[self::MINIFY_TOKENS['_objName']],
            ENT_COMPAT,
            'UTF-8'
        );

        // strtr replaces each token once and does not look again inside the
        // values it writes, so a value holding a token's text is kept as it
        // is.
        return strtr($this->minifiedTemplates[$key], $values);
    }

    /**
     * The parameters the script is configured with, which it puts into the
     * request body as they are. Only query evidence is taken, and the key is
     * everything after the 'query.' prefix, so 'query.id.usage' becomes
     * 'id.usage'. The session id and the sequence are left out, because the
     * record of a request's inputs is taken from these parameters and a
     * session id that differs on every page view would stop it ever
     * matching, so the cached response would be thrown away and the
     * snippets would run again on every page. A sealed Human Confidence
     * result and its page id are left out as well, and so are the keys in
     * Constants::EVIDENCE_NEVER_PASSED_ON. Keys and values are encoded as
     * the .NET builder encodes them.
     *
     * Evidence keys ignore letter case and arrive in the letters they were
     * first set with, so each key is lowered before it is matched against
     * the names left out, which are held in lower case.
     *
     * @param array<string, mixed> $evidence The accepted evidence
     * @return array<string, string>
     */
    private function getParameters(array $evidence): array
    {
        $parameters = [];
        foreach ($evidence as $key => $value) {
            if (
                stripos($key, 'query.') !== 0 ||
                in_array(strtolower($key), self::EXCLUDED_PARAMETERS, true) ||
                in_array(strtolower($key), Constants::EVIDENCE_NEVER_PASSED_ON, true) ||
                !is_scalar($value)
            ) {
                continue;
            }
            $name = substr($key, strlen('query.'));
            $parameters[self::encode($name)] = self::encode((string) $value);
        }

        return $parameters;
    }

    /**
     * Text quoted for a log message, with the control characters and every
     * character outside ASCII escaped so that it cannot start a new log
     * line.
     */
    private static function quotedForLog(string $text): string
    {
        return (string) json_encode(
            $text,
            JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    /**
     * Encode a value as .NET's WebUtility.UrlEncode does, which is PHP's
     * urlencode with '!', '*', '(' and ')' left alone.
     */
    private static function encode(string $value): string
    {
        return str_replace(
            ['%21', '%2A', '%28', '%29'],
            ['!', '*', '(', ')'],
            urlencode($value)
        );
    }

    /**
     * True where the device property has exactly the value given. False
     * where there is no device data, no such property or no value.
     *
     * @param mixed $expected
     */
    private function deviceValueIs(FlowData $flowData, string $property, $expected): bool
    {
        try {
            $value = $flowData->get('device')->get($property);

            return $value instanceof AspectPropertyValue &&
                $value->hasValue &&
                $value->value === $expected;
        } catch (\Throwable $e) {
            return false;
        }
    }
}

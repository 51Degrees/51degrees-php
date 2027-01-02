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

namespace fiftyone\pipeline\agentsignature;

use fiftyone\pipeline\agentsignature\Http\HttpClient;

/**
 * Builds an AgentSignatureElement. Each setter gives the setting of the
 * same name, and a Pipeline configuration file that names this builder
 * calls them by name. Periods are whole milliseconds.
 *
 * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#configuration-options
 */
class AgentSignatureElementBuilder
{
    /** @var array<string, mixed> */
    private array $settings = [];

    /**
     * A PSR-16 cache (Psr\SimpleCache\CacheInterface) that holds key
     * directories as well as the element's own cache, so they last across
     * requests and across elements that share it. It also holds which failed
     * fetches were warned of.
     */
    public function setCache(object $cache): self
    {
        return $this->with('Cache', $cache);
    }

    /**
     * The client that fetches key directories, agent cards, and registries,
     * in place of the element's own. The client given looks up host names
     * and connects by itself. So it must look each name up once, check every
     * address with AddressCheck::isGloballyReachable, and connect only to
     * one that passed, or send the fetches through a proxy that does.
     *
     * @see https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md#obtaining-the-key
     */
    public function setHttpClient(HttpClient $client): self
    {
        return $this->with('HttpClient', $client);
    }

    /**
     * The clock that created and expires are compared with, and that the
     * warnings in a supplied cache are timed by. How long a directory is
     * kept does not follow it.
     *
     * @param callable(): float $clock gives the time in seconds
     */
    public function setClock(callable $clock): self
    {
        return $this->with('Clock', $clock);
    }

    public function setCacheSize(int $size): self
    {
        return $this->with('CacheSize', $size);
    }

    public function setCacheLifetime(int $milliseconds): self
    {
        return $this->with('CacheLifetime', $milliseconds);
    }

    public function setNegativeCacheLifetime(int $milliseconds): self
    {
        return $this->with('NegativeCacheLifetime', $milliseconds);
    }

    public function setWaitBudget(int $milliseconds): self
    {
        return $this->with('WaitBudget', $milliseconds);
    }

    public function setFetchTimeout(int $milliseconds): self
    {
        return $this->with('FetchTimeout', $milliseconds);
    }

    public function setClockSkew(int $milliseconds): self
    {
        return $this->with('ClockSkew', $milliseconds);
    }

    public function setMaxLifetime(int $milliseconds): self
    {
        return $this->with('MaxLifetime', $milliseconds);
    }

    /**
     * @param string|array<string> $registry an address, or a list of them
     */
    public function setRegistry($registry): self
    {
        return $this->with('Registry', $registry);
    }

    public function setAllowLegacySignatureAgent(bool $allow): self
    {
        return $this->with('AllowLegacySignatureAgent', $allow);
    }

    public function setAllowInlineDirectory(bool $allow): self
    {
        return $this->with('AllowInlineDirectory', $allow);
    }

    public function setTrustForwardedEvidence(bool $trust): self
    {
        return $this->with('TrustForwardedEvidence', $trust);
    }

    /**
     * The scheme every request to the site has.
     *
     * @param string $scheme http or https, in lower case
     */
    public function setFixedScheme(string $scheme): self
    {
        return $this->with('FixedScheme', $scheme);
    }

    public function setMaxResponseBytes(int $bytes): self
    {
        return $this->with('MaxResponseBytes', $bytes);
    }

    /**
     * The PHP command-line binary the element's own client runs its host
     * name lookups with, in a process of its own. Without it, the client
     * uses this PHP where it runs from the command line, and otherwise php
     * in PHP's own bin folder.
     */
    public function setLookupPhpPath(string $path): self
    {
        return $this->with('LookupPhpPath', $path);
    }

    /**
     * @throws \InvalidArgumentException a setting is out of range
     */
    public function build(): AgentSignatureElement
    {
        return new AgentSignatureElement($this->settings);
    }

    /**
     * @param mixed $value
     */
    private function with(string $name, $value): self
    {
        $this->settings[$name] = $value;

        return $this;
    }
}

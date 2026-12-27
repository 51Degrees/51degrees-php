# 51Degrees Pipeline Agent Signature (PHP)

`AgentSignatureElement` for the 51Degrees Pipeline API reads the three HTTP
request headers an automated agent sends when it signs a request under the
IETF Web Bot Auth protocol, `Signature`, `Signature-Input` and
`Signature-Agent`. It checks the signature against a key the agent
publishes, and reports what the signature proves under the element data key
`agent-signature`. The
[agent signature element specification](https://github.com/51Degrees/specifications/blob/main/pipeline-specification/pipeline-elements/agent-signature-element.md)
describes every step.

A request that carries a Web Bot Auth signature says it was sent by an
automated agent, whether or not the signature checks out. So the element
also sets `IsCrawler` true in the device detection data, whatever device
detection read from the User-Agent. Human Confidence, which runs after it,
then gives Low.

## When a request carries a Web Bot Auth signature

A request carries one when it has both `Signature` and `Signature-Input`,
and a member of `Signature-Input` has a value that is an Inner List with
`tag="web-bot-auth"` among its parameters, and the member of `Signature`
with the same label holds a Byte Sequence. Whether the signature checks out
does not matter, so every Invalid, Unverified, Timeout and Verified outcome
with such a signature sets `IsCrawler`. `Signature-Agent` does not matter
either. A request with neither header, with one of them alone, with a
header that cannot be read, or whose signatures carry another tag or none,
leaves `IsCrawler` as device detection set it.

## Using it

Add the element after device detection. Where device detection comes after
it, the element writes a warning when the Pipeline is built, and a signed
request keeps the `IsCrawler` that device detection gives.

```php
use fiftyone\pipeline\agentsignature\AgentSignatureElement;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\devicedetection\DeviceDetectionOnPremise;

$pipeline = (new PipelineBuilder())
    ->add(new DeviceDetectionOnPremise())
    ->add(new AgentSignatureElement())
    ->build();

$flowData = $pipeline->createFlowData();
$flowData->evidence->setFromWebRequest();
$flowData->process();

echo $flowData->get('agent-signature')->get('AgentSignature')->value;
echo $flowData->get('device')->get('IsCrawler')->value ? 'crawler' : 'not a crawler';
```

Where the Pipeline has no device detection, the element writes nothing
there, adds no error, and still gives its own properties.

## Properties

| Name | Description |
|---|---|
| AgentSignature | The outcome, one of Absent, Invalid, Unverified, Timeout and Verified. Always has a value. |
| AgentSignatureReason | Why the outcome is what it is, one of the reason codes in the specification. Always has a value. |
| AgentSignatureAgent | The `Signature-Agent` member value as the agent sent it. |
| AgentSignatureKeyId | The `keyid` signature parameter. |
| AgentSignatureAlgorithm | The algorithm settled on, such as `ed25519`. |
| AgentSignatureCreated, AgentSignatureExpires | The `created` and `expires` parameters, as `DateTimeImmutable`. |
| AgentSignatureNonce | The `nonce` parameter. Checking that a nonce is not reused is for the caller. |
| AgentSignaturePurpose | What the agent says it uses fetched pages for. |
| AgentSignatureName, AgentSignatureProductToken, AgentSignatureCardUrl | From the agent card, where there is one. |

Each is an `AspectPropertyValue`, which says why where it has no value.

## Settings

`AgentSignatureElementBuilder` has a setter for each setting, such as
`setWaitBudget`, and the constructor takes the settings by name in any
letter case, as a Pipeline configuration file gives them under
`BuildParameters`. Periods are whole milliseconds, from 0 to one year.

| Setting | Default | Notes |
|---|---|---|
| CacheSize | 1000 | The number of key directories held. |
| CacheLifetime | 86400000 | How long a fetched key directory is used for, 24 hours. A shorter `Cache-Control: max-age` is used where the response gives one. |
| NegativeCacheLifetime | 300000 | How long a failed fetch is remembered for, 5 minutes. |
| WaitBudget | 350 | How long a request waits, in all, for the key directories and agent cards its signatures need, before it reports Timeout. A site with few requests can set it high enough to read a registry or an agent card in one request, as a server may close a connection that is left open between two. |
| FetchTimeout | 5000 | The time limit on each fetch. For an agent's keys it counts from when the fetch started, and a fetch left unfinished past it is started again. For a registry or one of its cards it counts only the time requests wait on it, or with `WaitBudget` 0 the time between requests as described below. |
| ClockSkew | 60000 | The tolerance on `created` and `expires`. |
| MaxLifetime | 0 | The longest a signature may be valid for. 0 sets no limit. |
| Registry | none | The address of a registry of agent cards, or a list of them. |
| AllowLegacySignatureAgent | true | Whether `Signature-Agent` may be a bare quoted string. |
| AllowInlineDirectory | false | Whether a key set carried in a `data:` URI is used. Turn it on only where every caller is trusted, such as a test harness. |
| TrustForwardedEvidence | false | Whether a signature forwarded under the `query.` prefix is checked. Turn it on only in a service that receives forwarded Evidence and that no browser can reach. |
| MaxResponseBytes | 262144 | The most read from a key directory, agent card or registry. |
| LookupPhpPath | found | The PHP command-line binary the element's own client looks host names up with, in a process of its own. Without it, PHP itself where it runs from the command line, and otherwise `php` in PHP's own bin folder. |
| HttpClient | curl | An `Http\HttpClient` to fetch with, in code only. The one the element makes for itself uses the curl extension and never follows a redirect. The time limit it is given counts only the time the element waits on a request. |
| Clock | the system clock | A callable giving the time in seconds that `created` and `expires` are compared with, and that the warnings in a supplied cache are timed by, in code only. How long a directory is kept does not follow it. |
| Cache | none | A PSR-16 cache that keeps key directories, and which failed fetches were warned of, between requests, in code only. See below. |

## Keys and caching in PHP

Each element keeps the key directories it fetched for as long as it is in
use. That is the default, and it needs nothing set. PHP keeps nothing
between requests, so where the Pipeline is built for each request, as on a
site served by PHP-FPM, each request fetches the directory again.

To keep the directories between requests, supply a PSR-16 cache, a
`Psr\SimpleCache\CacheInterface`.

```php
use fiftyone\pipeline\agentsignature\AgentSignatureElementBuilder;

$element = (new AgentSignatureElementBuilder())
    ->setCache($cache)
    ->build();
```

The element writes a directory to that cache, as plain values, once a
signature has verified with it, and an element built for a later request
uses it while it is younger than the cache lifetime, without fetching it
again. A directory that could not be read, or that no signature has verified
with, is not written. The cache receives one entry for each key address a
signature has verified with, each up to the maximum response size, and up to
2,000 small entries for the warnings of failed fetches, so give it a size
limit of its own rather than sharing a store the application needs. Each
directory entry is written with a time to live of twice the cache lifetime,
as keys already held answer for one more lifetime while refreshes fail, and
each warning entry with a time to live of 60 minutes. On Linux, processes on
one host measure how old a directory entry is on a clock that setting the
system time does not move. Elsewhere, and between hosts, its age comes from the
system time, so keep the clocks of hosts that share a cache in step. A cache that
fails to read or write is left out, and the element's own cache answers.
The package suggests `psr/simple-cache` rather than requiring it, so an
application that supplies no cache installs nothing more.

A key directory or agent card that is fetched and cannot be read has one
warning in the log for each address and kind of document, for up to 1,000 of
them, and is logged at debug level after that. The kinds are a directory, the
keys at a `jwks_uri`, and an agent card. An address the element does not fetch,
or has no time left to fetch, is logged at debug level only. The addresses are
forgotten 60 minutes after the first of them, so the limit is for each hour,
and an address that still fails then has a warning again. With an HTTP client
of your own, a host name that resolves to an address that may not be fetched
counts as a failed fetch, so it is logged as a warning. The limit is for each
element in each PHP process.

Where a PSR-16 cache is supplied, every request that shares the cache also
shares one limit. The cache has 1,000 places, and the address and kind of
document choose one. A failure has a warning where its place is empty, and
then fills it for 60 minutes. Two addresses can share a place, and while it is
filled a failure of either is logged at debug level only. PSR-16 has no way to
fill a place and check it in one step, so a request reads back what it wrote,
and one whose place another request has filled since is logged at debug level.
Requests that fill the same place at almost the same moment can still each
write a warning. PHP processes that share a cache therefore share the limit
only as closely as the cache allows, and the most is 1,000 warnings an hour
for each process. A cache that fails leaves each element its own limit.

The warnings of a Timeout and of a shared secret algorithm have the same limit
for each element, with a supplied cache and without one.

The agent cards a registry names follow the same rules with a count of their
own, so they take no place among the 1,000 that requests name. Each read of a
registry ends with one warning that gives how many of its cards could not be
read, if any.

A request waits for its fetches for one wait budget in all, across every
signature it checks, and an agent card gets only the time the key
directories leave. A fetch that has not finished then is left as it is,
and the next request from that agent that uses the same element carries it
on. So the first request from an agent can report Timeout, which is not a
fault. A fetch runs only while a request waits on it. For an agent's keys
the fetch timeout counts from when the fetch started, so one left for longer
than that is started again by the next request rather than counted as a
failure. The registries are read as described below. Where a directory older
than the cache lifetime is refreshed, the request waits on the refresh for the wait
budget. Where the refresh has not finished by then, or has failed, the
directory last fetched answers while it is less than twice the cache
lifetime old. An element holds at most 20 fetches for agents' keys
unfinished, each with its connection open. A request that would start one more
is answered in the same way where a directory fetched earlier may still answer,
and otherwise reports Timeout. A fetch past its fetch timeout is dropped on the
next lookup. A fetch cannot outlive the PHP request that started it. The read of
the registries is not one of those 20, and it is never dropped.

The element's own client looks up each key address's host name itself,
once, checks each address it gets, and connects only to one that passed,
with no proxy. The address rule is the IANA Special-Purpose Address
Registries' (RFC 6890 sections 2.2.2 and 2.2.3, with globally reachable as
RFC 8190 section 2.1 defines it), and a multicast address is refused too.
The lookup runs in a PHP process of its own, which the client starts with
`proc_open` and reads without waiting on it, so a request waits for the
lookup only for the wait budget and then reports Timeout. The process is
stopped where the fetch timeout ends first, or where the request no longer
needs it. The client runs it with the PHP command-line binary that the
`LookupPhpPath` setting names. Without that setting, it uses PHP itself
where PHP runs from the command line, and otherwise `php` in PHP's own bin
folder, as under FPM the running binary is not the command-line one.

Where `proc_open` is disabled, or no command-line binary is found, as where
`open_basedir` leaves PHP's bin folder out, the client looks the name up on
the request, and the request waits for the lookup to end. It reports
Timeout where the lookup gave an address that passed, and Unverified with
DirectoryUnavailable where it gave none, gave only addresses that are
refused, or used up the fetch timeout. Setting `LookupPhpPath` to the
command-line binary, with `proc_open` allowed, keeps the lookup off the
request. A `LookupPhpPath` that is not a file PHP can run is refused when
the element is built.

A lookup process that cannot start, ends with an error, prints more than
64 KB or no list of addresses, or gives output `stream_select` cannot
wait on fails the fetch with the reason "the name lookup process failed",
and the request reports Unverified with DirectoryUnavailable. A process
still running when PHP runs its shutdown functions is stopped then, which
PHP also does where the request ended with an error.

The registries are read once for the life of the element. A registry or card
that counts as failed is not fetched again until the element is built again,
and only the card properties are affected. A request whose card has been read
gets it at once, without waiting for the rest of the read. Where two cards name
the same keys, the first one read stands, in the order of the registries and of
the cards in each. A read that one request leaves unfinished is carried on by
the next request that waits for a card, however much later, from the fetch it
stopped on.

Each registry and each card is a fetch of its own, with a fetch timeout of its
own. Only the time that requests have waited on it counts, added up over those
requests. One that uses up its fetch timeout, answers with an error, or loses
its connection between two requests counts as failed, with its warning, and the
read goes on with the next one. No card is fetched twice, and a card that is
listed twice counts once. A request whose key directories used all of its wait
budget leaves the read as it is.

With `WaitBudget` 0 no request waits, so the time between two requests counts
too, up to a twentieth of the fetch timeout for each. Only requests that look
for a card not yet read carry the read on. A registry or card that never answers
then takes about 20 of them before it counts as failed and its warning is
logged.

A registry of many cards that never answer takes long to read. Each of them
uses its whole fetch timeout in waiting, spread over the requests, and no
request waits longer than its wait budget.

## Human Confidence on a data file without IsCrawler

The element sets `IsCrawler` where device detection gave none, as with the
free Lite data file. Human Confidence checks when the Pipeline is built that
device detection supplies every property it reads, and the element does not
count. So a Pipeline whose device detection has no `IsCrawler` cannot run
Human Confidence, as with the .NET derived property element. The Lite file
also lacks the other device properties Human Confidence reads.

## Requirements

PHP 8.0 or later with the sodium, OpenSSL and JSON extensions, and curl for
the client the element makes for itself. The package requires
`51degrees/fiftyone.pipeline.core`.

## Tests

```bash
cd pipeline/agentsignature
phpunit --testsuite Unit
```

`tests/ParityTests.php` runs `tests/fixtures/web-bot-auth-corpus.json`, the
requests the .NET Agent Signature Element was given and what it answered,
and checks this element gives the same status, reason and `IsCrawler`.
`device-detection/onpremise/tests/AgentSignatureTests.php` runs the element
after on-premise device detection from a data file.

# Environment variable names

Every environment variable that the packages, examples, tests and CI scripts
of this repository read or set has a name that starts with `_51DEGREES_`,
because a POSIX shell cannot set a name that starts with a digit. Each name
holds one thing, and no name is filled from another.
[`ci/check-environment-variable-names.ps1`](ci/check-environment-variable-names.ps1)
fails on any other name, apart from the ones the operating system, the
runner, PHP or another tool defines, and the names only CI uses, which no
customer sets and which are named for what they hold. That script lists both.

## Keys

In CI each resource key and each license key is filled from the
organization secret of exactly its name. common-ci puts each one into the environment under that name.

| Name | What it holds | Read by |
| --- | --- | --- |
| `_51DEGREES_RESOURCE_KEY` | The resource key a person sets to run a cloud example. CI has no secret of this name. A test of an example gives the example the key it checks under this name. | The cloud examples of `device-detection/cloud`, `ip-intelligence` and `location`, the 51Did creator context example, and the step 1 Human Confidence gate of `pipeline/cloudrequestengine` |
| `_51DEGREES_RESOURCE_KEY_BESPOKE` | A resource key carrying every property the cloud tests of `device-detection/cloud`, `ip-intelligence` and `pipeline/cloudrequestengine` ask for. The location tests check only the location properties it includes, and fail when it includes none | The cloud tests of `device-detection/cloud`, `ip-intelligence`, `location` and `pipeline/cloudrequestengine`, the browser run of the cloud example, and the 51Did live test |
| `_51DEGREES_RESOURCE_KEY_BASIC` | A resource key on the basic data tier | The Human Confidence test in the `Staging` suite of `device-detection/cloud` that checks a key whose products do not offer `HumanConfidenceSource` gets none, which `.github/workflows/cloud-human-confidence.yml` runs against the staging cloud service |
| `_51DEGREES_RESOURCE_KEY_51DID` | The resource key of the 51Did account | The 51Did live test |
| `_51DEGREES_LICENSE_KEY` | A 51Degrees license key | The packages' `ci/fetch-assets.ps1`, to download the paid data files, the Human Confidence and 51Did creator context examples, which send it to the cloud to redeem a sealed result, and the JA4 Human Confidence gate of `pipeline/cloudrequestengine`, which sends it to the cloud's `json` endpoint |
| `_51DEGREES_LICENSE_KEY_BESPOKE` | A license key that carries the CloudV5Bespoke product | The Accept-CH tests of `device-detection/cloud`, which ask the cloud for one property at a time with it, and the test of the Human Confidence example, which gives it to the example as `_51DEGREES_LICENSE_KEY` |
| `_51DEGREES_LICENSE_KEY_51DID` | The license key of the 51Did account, used with `_51DEGREES_RESOURCE_KEY_51DID` | The 51Did live test |

## Settings

| Name | What it holds | Read by |
| --- | --- | --- |
| `_51DEGREES_CLOUD_ENDPOINT` | The address of the cloud service, including `/api/v4/`. The cloud request engine uses an address given in code or configuration first, then this variable, then the public service when both are blank (unset, empty or only whitespace). `cloud-51did.yml` reads it from the organization variable of the same name, and the build jobs have it once common-ci puts the organization's `_51DEGREES_` variables into the environment. | The published packages `51degrees/fiftyone.pipeline.cloudrequestengine` and `51degrees/fiftyone.pipeline.did`, and every cloud example and test apart from the `Staging` suite of `device-detection/cloud`, which reads `CLOUD_STAGING_ENDPOINT` instead |
| `_51DEGREES_DD_PATH` | The path of a Device Detection data file | The on-premise examples of `device-detection/onpremise` and `ip-intelligence`, their tests, and the fork safety test |
| `_51DEGREES_IPI_PATH` | The path of an IP Intelligence data file | The `51degrees/fiftyone.ipintelligence` package, which looks for the translations beside the data file when they are not in the data submodule, and its on-premise examples and tests |
| `_51DEGREES_EVIDENCE_YAML` | The path of a YAML evidence file, such as `20000 Evidence Records.yml` | The fork safety test, `device-detection/onpremise/configuration-tests/testForkSafety.php` |
| `_51DEGREES_EXAMPLE_URL` | The address of the web example that is already running, set by the browser runs in `device-detection/cloud/ci/run-integration-tests.ps1` and `device-detection/onpremise/ci/run-integration-tests.ps1` | The shared browser tests, [selenium-api-tests](https://github.com/51Degrees/selenium-api-tests) |
| `_51DEGREES_EXAMPLE_HTTP_PORTS` | The port the Human Confidence gate examples of `pipeline/cloudrequestengine` serve on, 5151 when unset. When it holds a list separated by commas, they use the first port | `pipeline/cloudrequestengine/examples/HumanConfidenceGate.php` and `HumanConfidenceJa4Gate.php` |
| `_51DEGREES_JA4_HEADER` | The request header in which the host's TLS terminator or load balancer puts the visitor's JA4 | `pipeline/cloudrequestengine/examples/HumanConfidenceJa4Gate.php` |
| `_51DEGREES_H2_HEADER` | The request header in which the host's TLS terminator or load balancer puts the visitor's HTTP/2 settings | `pipeline/cloudrequestengine/examples/HumanConfidenceJa4Gate.php` |
| `_51DEGREES_GA4_MEASUREMENT_ID` | A GA4 measurement ID, `G-...`. With `_51DEGREES_GA4_API_SECRET`, the holding page loads the Google tag and sends its GA4 client ID and session ID, and the server sends the level to GA4 as `derived_humanconfidence` on the page's `fod` event. Unset, nothing goes to GA4 | `pipeline/cloudrequestengine/examples/HumanConfidenceGate.php` |
| `_51DEGREES_GA4_API_SECRET` | A Measurement Protocol API secret for that GA4 stream. It stays on the server and is never put in a page | `pipeline/cloudrequestengine/examples/HumanConfidenceGate.php` |
| `_51DEGREES_GA4_ENDPOINT` | The address the Measurement Protocol event is posted to, `https://www.google-analytics.com/mp/collect` when unset. Google's validation server, `https://www.google-analytics.com/debug/mp/collect`, answers with what is wrong with an event and collects nothing. The gate's test sets it to its stand-in | `pipeline/cloudrequestengine/examples/HumanConfidenceGate.php` |
| `_51DEGREES_EXAMPLE_LANG` | The language of that example, `php`, set by the same browser runs | The shared browser tests |
| `_51DEGREES_WARNINGS_AS_ERRORS` | `true`, in any case, to make compiler warnings errors when an on-premise extension is built. Unset or any other value, the build shows warnings and goes on. Each package's `ci/build-project.ps1` sets it to `true` when it is not set, as do `.github/workflows/extensions-valgrind.yml`, `.github/workflows/extensions-thread-safe-php.yml` and `device-detection/onpremise/dev/docker-build-test.sh` | The `config.m4` of `device-detection/onpremise` and of `ip-intelligence`, when `./configure` runs, and the `config.w32` of `ip-intelligence` |

The reader tests set `_51DEGREES_TEST_SET` and `_51DEGREES_TEST_UNSET` for
themselves and read them back. The lookup tests of `pipeline/agentsignature`
set `_51DEGREES_TEST_LOOKUP_PID` to the file their stand-in lookup process
writes its process id to.

## Workflows

| Name | What it holds | Set and read by |
| --- | --- | --- |
| `MIRROR_PUSH_TOKEN` | A token that can push to the mirror repositories Packagist reads, and nothing else. It comes from the organization secret of the same name. It is a secret only CI uses, so it has no `_51DEGREES_` prefix. | `.github/workflows/mirror.yml`, `ci/mirror-tags.ps1` and `.github/workflows/did-publish.yml` |
| `CLOUD_STAGING_ENDPOINT` | The address of the staging cloud service, including `/api/v4/`. It comes from the organization variable of the same name. It is a name only CI uses, so it has no `_51DEGREES_` prefix, and common-ci does not export it. | Set by `.github/workflows/cloud-human-confidence.yml`, read by the `Staging` suite of `device-detection/cloud`, the Human Confidence tests of what the staging cloud service serves and the production one does not |
| `RESOURCE_KEY_BESPOKE_STAGING` | A resource key on the Bespoke product that the staging cloud service accepts. It comes from the organization secret of the same name. It is a name only CI uses, so it has no `_51DEGREES_` prefix, and common-ci does not export it. | Set by `.github/workflows/cloud-human-confidence.yml`, read by the `Staging` suite of `device-detection/cloud` |
| `_51DEGREES_INPUT_VERSION`, `_51DEGREES_VERSION`, `_51DEGREES_TREE` | The version given to a dry run, the version being published, and the tree published under it | `.github/workflows/did-publish.yml` |
| `_51DEGREES_CONFIGURE_OPTIONS` | The options `./configure` is given for one extension | `.github/workflows/extensions-thread-safe-php.yml` |
| `_51DEGREES_COMMON_CI` | The folder of a common-ci checkout, where the release plan scripts look for `steps/release-plan.ps1` | Set by `.github/workflows/release-plan.yml` and `ci/publish-package.Tests.ps1`, read by `ci/packages.ps1` |

## Deprecated names

A customer's setting under a name the variable had before keeps working.
Where the variable that replaced it is unset or empty (or, for
`_51DEGREES_CLOUD_ENDPOINT` in the cloud request engine, only
whitespace), the old name is read, and its use is reported once as a
warning naming the variable to set instead: through the pipeline's logger
in the packages, and to the PHP error log or standard error in the
examples and scripts, which have no logger. Where both are set, the new
name is used.
[`ci/check-environment-variable-names.ps1`](ci/check-environment-variable-names.ps1)
allows these names only in the files that read them and the tests of that
code.

| Deprecated name | Read as | Read by |
| --- | --- | --- |
| `FOD_CLOUD_API_URL` | `_51DEGREES_CLOUD_ENDPOINT` | The published packages `51degrees/fiftyone.pipeline.cloudrequestengine` and `51degrees/fiftyone.pipeline.did`, which keep the constants `Constants::FOD_CLOUD_API_URL`, `Constants::MESSAGE_ENDPOINT_VARIABLE_DEPRECATED` and `DidClient::ENDPOINT_VARIABLE` |
| `resource_key` | `_51DEGREES_RESOURCE_KEY` | The cloud examples of `device-detection/cloud`, `ip-intelligence` and `location` |
| `cloud_endpoint` | `_51DEGREES_CLOUD_ENDPOINT` | The cloud examples of `device-detection/cloud` |
| `RESOURCE_KEY`, `LICENSE_KEY` | `_51DEGREES_RESOURCE_KEY`, `_51DEGREES_LICENSE_KEY` | The 51Did creator context example |
| `51DEGREES_DD_PATH` | `_51DEGREES_DD_PATH` | The on-premise examples of `device-detection/onpremise` |
| `IPINTELLIGENCEDATAFILE` | `_51DEGREES_IPI_PATH` | The `51degrees/fiftyone.ipintelligence` package and its examples |
| `FIFTYONE_DATA_FILE` | `_51DEGREES_DD_PATH` | The fork safety test |
| `FIFTYONE_UA_CSV`, `_51DEGREES_UA_CSV`, `FIFTYONE_WRAPPER` | Nothing. The fork safety test reads an evidence file named by `_51DEGREES_EVIDENCE_YAML`, and loads no wrapper file | The fork safety test, which reports that the name is no longer read |

## Adding a name

A new name starts with `_51DEGREES_`, holds one thing, and is added to this
list in the same change. A resource key or a license key gets an
organization secret of exactly its name. A setting only this repository uses lives in this repository's own
files rather than in a variable, as the SWIG version does in each
`on-premise/generate-wrapper.sh`. A name that is replaced stays readable as a
deprecated name, and is added to the table above.

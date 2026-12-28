# PHPry

## Overview

PHPry peels back layers of PHP obfuscation to make source code easier to read and inspect.

PHPry is an independently maintained fork of [PHPDeobfuscator](https://github.com/simon816/PHPDeobfuscator), originally created by Simon816. See [LICENSE](LICENSE) for the MIT license and original copyright notice.

It is implemented in PHP with the help of [PHP-Parser](https://github.com/nikic/PHP-Parser).

## Features

- Reduces all constant expressions e.g. `1 + 2` is replaced by `3`
- Safely run whitelisted PHP functions e.g. `base64_decode`
- Deobfuscate `eval` expressions
- Unwrap deeply nested obfuscation
- Filesystem virtualization
- Variable resolver (e.g. `$var1 = 10; $var2 = &$var1; $var2 = 20;` can determine `$var1` equals `20`)
- Rewrite control flow obfuscation
- Rewrite `$GLOBALS["..."]` calls — resolves obfuscated function dispatch through global string variables and through closure literals, including symbolic evaluation of the closure body when arguments are constant

## Installation

Requires PHP 8.0+ and [Composer](https://getcomposer.org/).

### From Packagist

Install [fioa8c/phpry](https://packagist.org/packages/fioa8c/phpry) from your Composer project root:

```sh
composer require fioa8c/phpry:0.1.1
```

Run PHPry from the same directory:

```sh
php vendor/fioa8c/phpry/index.php -f input.php
```

### From source

Run `composer install` in the root of this project to fetch dependencies.

### With Docker

A `Dockerfile` (pinning `php:8.5-cli-bookworm`) is also included. To build the image:

```
docker build -t phpry .
```

The image's default command is `php index.php` with no arguments, which prints
usage when you run `docker run --rm phpry`. To run
the tool against a file on your machine, see
[Running a sample in Docker](#running-a-sample-in-docker).

The image is a snapshot: the Dockerfile does `COPY . /app`, so rebuild after
changing the source.

## Usage

### CLI

```
php index.php -f filename [-t] [-o] [-a] [-j] [-c] [-x] [-e] [-u] [-r] [-z]

required arguments:

-f    The obfuscated PHP file

optional arguments:

-t    Dump the output node tree for debugging
-o    Output comments next to each expression with the original code
-a    Append a security-analysis text report after the deobfuscated code
-j    Append a security-analysis JSON report after the deobfuscated code
-c    Strip all comments from the input (runs first, so -o/-a annotations remain)
-x    Execute provably pure user functions in a sandbox to resolve decoder calls
-e    Capture nested eval layers with the optional php-eval-hook extension
-u    Remove unused assignments when the analysis can prove they are safe to drop
-r    Rename obfuscated variables when the code makes their role clear
-z    Rebuild PHP from functions that z5encrypt turned into bytecode (reads bytes, runs nothing)
```

`-h`, or running with no arguments, prints usage.

The deobfuscated output is printed to STDOUT. When `-a` and `-j` are combined, the text report is emitted first, then a `===== Analysis (JSON) =====` divider, then the JSON document.

### Pure-function execution (`-x`)

Many obfuscators route every string through a small set of decoder functions built from loops, static lookup tables and character substitution — constructs the static reducer cannot fold. With `-x`, a function is executed for real, and its return value substituted, but **only** if it passes a default-deny purity analysis: an explicit allowlist of AST node types and side-effect-free builtins, applied recursively across everything the function calls. Globals and superglobals, dynamic calls, variable variables, objects, closures, callbacks, output, `eval`/`include` and by-reference parameters all disqualify a function, and static variables are permitted only as write-once lazy-initialised lookup tables.

Approved functions run in a separate `php -n` process with `disable_functions` covering process, filesystem, network and environment access, an `open_basedir` confined to a throwaway directory, memory and time limits, and a wall-clock timeout. Each call is executed twice and refused if the two results differ.

This still means running attacker-authored code, so it is **off by default and opt-in**. When analysing untrusted samples, run it inside the container using the hardened invocation in [Running a sample in Docker](#running-a-sample-in-docker).

### Running a sample in Docker

The tool lives at `/app` inside the image; your sample does not. Bind-mount the
directory that holds it (read-only) and override the default command, passing
the *container* path to `-f`:

```
docker run --rm -v "$PWD/samples:/samples:ro" phpry \
  php index.php -f /samples/obfuscated.php
```

Any host directory works:

```
docker run --rm -v "/path/to/malware:/samples:ro" phpry \
  php index.php -f /samples/suspicious.php > deobfuscated.php
```

The deobfuscated source goes to stdout, so redirect it on the host. Nothing is
written inside the container: `index.php` seeds the input into the in-memory
Flysystem at `/var/www/html/<basename>`, not the real filesystem.

#### Hardened invocation

Recommended whenever you pass `-x`, since that executes code from the sample:

```
docker run --rm \
  --network none \
  --read-only \
  --tmpfs /tmp:rw,noexec,nosuid,size=512m \
  --user "$(id -u):$(id -g)" \
  -m 2g \
  -v "$PWD/samples:/samples:ro" \
  phpry \
  php index.php -f /samples/obfuscated.php -x
```

Two of these matter specifically for `-x`:

- **`--tmpfs /tmp` is required alongside `--read-only`.** The sandbox worker
  writes its script to a throwaway directory under `sys_get_temp_dir()`. With a
  read-only root filesystem and no writable `/tmp`, the worker cannot start and
  `-x` silently produces no extra reductions instead of failing loudly.
- **`--network none` is safe.** The sandbox subprocess never needs the network,
  and removing it closes the last escape route if something slips past the
  purity gate.

Drop `--user "$(id -u):$(id -g)"` if you hit permission errors; the container
only needs to write to `/tmp`, which the tmpfs already provides.

### Web Server

Start the web interface locally on macOS or Linux with PHP CLI and Composer:

```sh
composer install
php -S 127.0.0.1:8080 -t web/public
```

Open [PHPry on localhost](http://127.0.0.1:8080). Paste PHP or choose a UTF-8 file (up to 256 KiB). The comparison aligns both versions and highlights edits. In the decoded view, supported indirect calls show their inferred function names and constant helper results can appear as literals. Open a group to review similar findings and jump to their lines in either view.

Use the language selector to switch the interface and reports between English and Brazilian Portuguese. PHPry starts with the browser's first supported language and remembers your selection on future visits.

To run the browser regression test used by GitHub Pages, build the static site and run Playwright from the repository root:

```sh
composer install
npm --prefix web/browser ci
npm --prefix web/browser exec -- playwright install --only-shell chromium
npm --prefix web/browser run build
npm --prefix web/browser test
```

The main behavior report summarizes network transfers, file operations, and WordPress callbacks with known effects. For simple local cURL and file handles, the report links the operation to its setup and shows statically known details such as the HTTP method, body configuration, or append mode. A literal destination indication identifies a value that PHPry could resolve without including that value in the summary. Hook registrations and routine option reads are available in the collapsed WordPress context section.

The call inspector models a limited set of expressions, simple static helpers, bounded loops and lookup tables initialized near the top of the file. It infers targets from that initialization state and leaves unsupported expressions unresolved. Behavioral findings describe what the code can do under the inferred targets. Some decoded `eval` blocks use a display syntax that cannot be parsed as PHP, so their findings may have no exact line link.

For a public deployment, use `web/public` as the document root and run the PHP service as an unprivileged user in an isolated environment with outbound network access disabled. Keep request bodies out of logs, limit concurrent requests and disable response buffering for `analyze.php` so progress events reach the browser as the analyzer emits them. The endpoint already limits input and output sizes, worker memory and analysis time.

### Online deployment

The [GitHub Pages workflow](.github/workflows/pages.yml) publishes the static frontend and the browser analyzer. Set **Settings → Pages → Source** to **GitHub Actions**. The browser mode runs PHPry in a Web Worker using [WordPress Playground's PHP.wasm](https://developer.wordpress.org/playground/developers/architecture/php-wasm-packages/). It reads the submitted source as data in memory and sends only requests for static assets. The runtime's upstream source is in the [WordPress Playground repository](https://github.com/WordPress/wordpress-playground).

Browser mode accepts up to 2 MiB and 120,000 lines. Opening a file preserves its bytes for analysis, including files with mixed encodings. The displayed text substitutes invalid UTF-8 sequences. Editing the source uses the edited text for the next analysis. For large files, the comparison shows the first 20,001 lines of the original and the analyzer can return a partial risk report. API mode accepts up to 256 KiB and 20,001 lines.

For the PHP API, deploy [render.yaml](render.yaml) as a Render Blueprint. It builds the image in [web/Dockerfile](web/Dockerfile) on the free plan. The image serves only the analysis and health endpoints, runs as `www-data`, and uses a Linux seccomp filter to deny network access to the analysis subprocess. Its `PHPRY_WEB_ORIGIN` must match the Pages origin, such as `https://fioa8c.github.io`, without the repository path or trailing slash.

For the optional API mode, set the GitHub Actions repository variable `PHPRY_API_URL` to its public HTTPS URL ending in `/analyze.php` and run **Deploy PHPry to GitHub Pages**. The hosted UI defaults to browser analysis where supported. The Render free service can take about a minute to start after inactivity. See the [GitHub Pages deployment guide](https://docs.github.com/en/pages/getting-started-with-github-pages/using-custom-workflows-with-github-pages) and [Render free plan documentation](https://render.com/docs/free).

The form in the root `index.php` remains available for existing integrations. The optional `?analyze=text|json|both` query parameter appends a security-analysis report (mirrors the CLI `-a`/`-j` flags).

## Security analysis

After deobfuscation, the optional analysis pass scans the deobfuscated AST and lists:

- **Sources** — reads of attacker-controlled superglobals (`$_GET`, `$_POST`, `$_REQUEST`, `$_COOKIE`, `$_FILES`, `$_SERVER`, `$_ENV`, `$GLOBALS`) and pseudo-streams (`file_get_contents('php://input')`, etc.).
- **Sinks** — calls to dangerous PHP primitives, grouped by category: `code_exec` (`eval`, `assert`, `preg_replace` with `/e`, …), `os_exec` (`system`, `exec`, backticks, …), `dynamic_inc` (`include`/`require` with non-literal arg), `dispatch` (variable function/method/`new`), `deser` (`unserialize`), `file_write` (`file_put_contents`, `unlink`, …), `network` (`curl_exec`, `fsockopen`, …), `mail`, `header_inj` (`header()` with non-literal arg), and `obfusc` (`base64_decode`, `gzinflate`, `pack`, …).
- **Context** — every finding is tagged `auto-exec` (runs at script load) or `in-function:<qualified-name>` (only runs if that function is invoked).

The report uses best-effort taint tracking to flag sinks that receive data from known sources, including through simple assignments and some user-defined function returns. The analysis follows source order, so branches can cause it to miss real flows or flag flows that never run. Verify reported flows and exploitability by hand.

## Examples

#### Input
```php
<?php
eval(base64_decode("ZWNobyAnSGVsbG8gV29ybGQnOwo="));
```
#### Output
```php
<?php

eval /* PHPDeobfuscator eval output */ {
    echo "Hello World";
};
```

#### Input
```php
<?
$f = fopen(__FILE__, 'r');
$str = fread($f, 200);
list(,, $payload) = explode('?>', $str);
eval($payload . '');
?>
if ($doBadThing) {
    evil_payload();
}
```

#### Output
```php
<?php

$f = fopen("/var/www/html/input.php", 'r');
$str = "<?\n\$f = fopen(__FILE__, 'r');\n\$str = fread(\$f, 200);\nlist(,, \$payload) = explode('?>', \$str);\neval(\$payload . '');\n?>\nif (\$doBadThing) {\n    evil_payload();\n}\n";
list(, , $payload) = array(0 => "<?\n\$f = fopen(__FILE__, 'r');\n\$str = fread(\$f, 200);\nlist(,, \$payload) = explode('", 1 => "', \$str);\neval(\$payload . '');\n", 2 => "\nif (\$doBadThing) {\n    evil_payload();\n}\n");
eval /* PHPDeobfuscator eval output */ {
    if ($doBadThing) {
        evil_payload();
    }
};
?>
if ($doBadThing) {
    evil_payload();
}
```

#### Input
```php
<?php
$x = 'y';
$$x = 10;
echo $y * 2;
```

#### Output
```php
<?php

$x = 'y';
$y = 10;
echo 20;
```

#### Input
```php
<?php
$decode = function ($x) {
    return strrev($x);
};
$out = $GLOBALS['decode']('hello');
```

#### Output
```php
<?php

$decode = function ($x) {
    return strrev($x);
};
$out = "olleh";
```

#### Input
```php
<?php
goto label4;
label1:
func4();
exit;
label2:
func3();
goto label1;
label3:
func2();
goto label2;
label4:
func1();
goto label3;
```

#### Output
```php
<?php

func1();
func2();
func3();
func4();
exit;
```

## Tests

Run the test suite from the repository root:

```
php test.php
```

The runner discovers every `tests/*.txt` fixture file and prints `pass`/`failed` per `INPUT`/`OUTPUT` block.

The [static decoding cases](tests/decode-quality.php) run through the same worker as the web API. Eleven synthetic examples must reduce to the expected literal. A twelfth checks that request-dependent input remains unresolved. Additional regression cases check that unknown effects and unbounded loops are preserved.

## Release checklist

Use `v0.1.1` as an example and substitute the version you plan to release.

1. **Tag the tested commit.** With the intended `master` commit checked out and CI green, create and push the tag. The push triggers the Packagist webhook.

   ```sh
   git tag -a v0.1.1 -m "PHPry v0.1.1"
   git push origin refs/tags/v0.1.1
   ```

2. **Publish the GitHub release** from that tag.

   ```sh
   gh release create v0.1.1 --repo fioa8c/PHPry --verify-tag --title "PHPry v0.1.1" --generate-notes
   ```

3. **Confirm Packagist indexed the tag.** Check that the new version appears on the [PHPry package page](https://packagist.org/packages/fioa8c/phpry). If it is missing, check the latest push delivery in the [repository webhook settings](https://github.com/fioa8c/PHPry/settings/hooks).
4. **Verify the install.** In an empty directory, install the exact version and check that Composer reports the expected version and source commit.

   ```sh
   composer require fioa8c/phpry:0.1.1
   composer show fioa8c/phpry
   ```

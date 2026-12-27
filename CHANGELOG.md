# Changelog

## v0.1.0

The first release as PHPry builds on [PHPDeobfuscator](https://github.com/simon816/PHPDeobfuscator), originally created by Simon816. It carries forward the original Git history and MIT license.

### Highlights since upstream

- PHP 8.0+ support and a Docker build based on PHP 8.5.
- Broader expression reduction and variable tracking, including array operations, global function dispatch, and constant user-function calls.
- Optional text and JSON security reports that list sources, sinks, and execution context.
- Optional sandboxed evaluation of eligible decoder functions, removal of unused assignments, and evidence-based variable renaming.

### Install and run

Extract the release source, run `composer install` in the project directory, then run `php index.php -f input.php`. See the [README](README.md) for Docker and reporting options.

The security report includes best-effort taint tracking through simple assignments and some function returns. Dynamic evaluation is opt-in. Nested `eval` capture requires the separate `php-eval-hook` extension.

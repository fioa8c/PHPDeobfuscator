# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project

PHP source-code deobfuscator that statically reduces obfuscated PHP by symbolically executing what it can prove safe and rewriting the AST. Built on `nikic/PHP-Parser` v4. Requires PHP 8.0+; the Dockerfile pins `php:8.5-cli-bookworm`.

## Commands

- Install deps: `composer install`
- Run the test suite: `php test.php` (preferred: `php -d error_reporting=E_ALL test.php`). The script discovers every `tests/*.txt` file, runs each `INPUT`/`OUTPUT` block through the full pipeline, and prints `pass`/`failed` per case. There is no PHPUnit, no `--filter`; to run a single case temporarily edit `test.php` or move other test files aside.
- Deobfuscate a file from CLI: `php index.php -f <file> [-t] [-o] [-a] [-j] [-c] [-x] [-e] [-u] [-r] [-z]` (`-t` dumps the resulting node tree; `-o` annotates each reduced expression with its original source; `-a`/`-j` append a security-analysis report in text/JSON; `-c` strips the input's comments, running before any pass so `-o`/`-a` annotations are preserved; `-x` enables sandboxed execution of provably pure user functions — see **Pure-function execution** below; `-e` dynamically peels nested `eval()` layers by running the sample under the php-eval-hook extension — see **Eval-hook peeling** below; `-u` removes dead code the reduced program no longer uses — see **Dead-code elimination** below; `-r` gives obfuscated-looking variables evidence-backed readable names — see **Variable renaming** below; `-z` rebuilds PHP from z5encrypt bytecode — see **z5encrypt disassembly** below). `-h`, or running with no args, prints usage; a missing/unreadable `-f` prints an error plus usage to stderr and exits non-zero (`usage()` lives in `index.php`).
- Web entrypoint: `index.php` also serves a simple textarea form when accessed via SAPI.
- Docker: `docker build -t phpdeobf . && docker run --rm phpdeobf` runs `php index.php` inside the container.

## Architecture

The deobfuscator is a two-pass AST rewrite around PHP-Parser. `Deobfuscator::deobfuscate()` (`src/Deobfuscator.php`) wires it all together:

1. **First pass — `ControlFlowVisitor`** rewrites `goto`/label control-flow obfuscation by building `CodeBlock` graphs (`src/ControlFlowVisitor.php`) and re-serialising them into structured statements. The pass mutates the tree as it goes and throws on shapes it cannot model, so `deobfuscate()` keeps a pristine clone whenever the tree contains a `goto` or label: if the pass throws, a note goes to `error_log` and the second pass runs on the clone with the goto code left as written.
2. **Second pass — a stack of visitors run in order:**
   - `AddOriginalVisitor` (only when `-o` / `$dumpOrig`) snapshots each node's original source.
   - `Resolver` tracks lexical scope, name scope (namespace/class/function/method/trait), constants, and rewrites `Expr\AssignOp` into `Assign(BinaryOp)`. It owns the `Scope` chain and resolves any variable expression to a `VarRef`. Branch/loop constructs only make *uncertain* the variables they may write (`branchMutatedNames`/`loopMutatedNames`), so read-only variables stay reducible inside them; a `switch` now narrows the same way at each `case` boundary (previously every `case` marked *every* variable mutable), to the switch's written names, falling back to marking every variable mutable when a case writes `$GLOBALS[...]` or does something unanalysable (variable-variables, `extract`/`parse_str`). This matters at the top level, where `$GLOBALS[...]` aliases the global scope: it lets a global `switch` dispatcher (`$fn = $GLOBALS['hp']['cb']; @$fn($x)`) resolve, a common webshell shape.
   - `ResolveValueVisitor` opportunistically attaches a `ValRef` to every `Expr` it can prove a value for, stored as the `AttrName::VALUE` node attribute. Downstream reducers consume that attribute via `Utils::getValue` / `Utils::getValueRef`.
   - `ReducerVisitor` dispatches each node to a registered `Reducer` keyed by node class. Reducers may return a replacement node or a `MaybeStmtArray` (a sentinel that gets unfolded into multiple statements only when the parent is `Stmt\Expression`). It is also the robustness boundary for evaluating attacker-chosen operands: PHP warnings raised inside a reducer are swallowed (never printed), and any `\Error` a reduction throws (`ArithmeticError` on `1 << -1`, an object in string context, …) skips that one reduction instead of aborting the file. Operators fetch operands through `Utils::getOperandValue`, which treats objects as unknown.
   - `MetadataVisitor` (only with `$annotateReductions`) annotates the printed output with the original code per reduction.

`ExtendedPrettyPrinter` handles the fake nodes (`EvalBlock`, etc.) when emitting source. The input is parsed with PHP 7 precedence, so a concatenation under `+`, `-`, `<<` or `>>` is always printed in parentheses: PHP 8 would group it differently without them. Fixture coverage: `tests/precedence.txt`.

### Security analysis (`src/Analysis/`)

A separate, optional pass invoked via `Deobfuscator::analyze()` (not part of `deobfuscate()`) — the CLI runs it on the *deobfuscated* code when `-a`/`-j` are passed, the web entrypoint via `?analyze=text|json|both`. `SecurityAnalysisVisitor` walks the tree producing `Finding`s collected into `Findings`. It is mostly a syntactic scan, plus a light **taint pass**: each dangerous sink is annotated `tainted by <source>` when its argument derives from an attacker-controlled or remote source — a superglobal, `getenv()`, a `file_get_contents`/`fopen`/… of an `http(s)`/`ftp` URL or `php://input`, or `curl_exec`. Taint is found both syntactically in the sink's argument subtree and through a best-effort per-scope forward map over simple assignments, so `$x = $_POST['c']; eval($x);` and `$c = file_get_contents('http://…'); eval($c);` are both flagged. The map follows document order and does not reason about branches, so it can miss a flow but rarely invents one. A sink fed by a call to a **user function whose return value derives from a source** is also flagged — e.g. `eval(dec($blob));` where `dec()` reads `$_SERVER` internally and returns it (the key-gated Spyc-monitor pattern). This comes from a bounded pre-pass (`beforeTraverse()`) that computes each free function's return-value taint ahead of the main walk, so it is independent of definition order (PHP hoists declarations) and iterates to a fixpoint for transitive chains (`a()` returns `b()` returns a source). It covers free functions only (method return taint has no consumer in the argument-subtree scan) and inherits the coarse stance that any `$_SERVER` read is attacker-controlled. `DangerousCatalog` is the lookup table classifying sinks by category (`code_exec`, `os_exec`, `dispatch`, `deser`, …) and recognising attacker-controlled sources (superglobals, `php://input`). Each finding is tagged `auto-exec` or `in-function:<name>` for execution context. `ReportFormatter` renders `Findings` as `formatText()` / `formatJson()`.

### Pure-function execution (`src/PureFunction/`, opt-in via `-x`)

Off by default; enabled by `Deobfuscator::__construct(..., $executePureFunctions = true)` or the `-x` CLI flag. It exists for obfuscators that funnel every string through decoder functions built from loops, static lookup tables and character substitution — constructs the symbolic reducer cannot fold, and which would otherwise require reimplementing a PHP interpreter one node type at a time.

`FuncCallReducer::tryInlineUserFunction` still tries symbolic reduction first; only when that yields nothing does it fall back to `tryExecutePure`, so **default behaviour is byte-identical with the flag off**.

Symbolic inlining replaces the call with the scalar its reduced body `return`s, which deletes every other statement of that body from the program. `extractInlinedReturn` therefore only accepts a body whose other statements are provably inert (`$var = <side-effect-free expr>;` stores, bare pure expressions, `global`, no-ops - see `Utils::isSideEffectFree`, shared with the dead-code pass). A residual `file_put_contents(...)`, `echo`, or an `if` holding an earlier `return` leaves the call as written: otherwise the side effect would vanish from the output and the `-a` report would list the sink as dormant, or the wrong `return` would be chosen. Fixtures: the tail of `tests/user-functions.txt`.

- `PurityAnalyzer` is the security gate and is **default-deny**: an explicit allowlist of node types and pure builtins, with anything unrecognised rejecting the whole function. It rejects globals/superglobals, dynamic calls (`$f()`), variable variables, objects, closures, callbacks, output, `eval`/`include`, byref params and more, and it recurses through the callee graph so a function is only pure if everything it calls is too. Static variables are allowed **only** in the lazy-init idiom (`static $a = null; if ($a === null) { … }`) so a static acts as a write-once memo table — otherwise inlining `function c(){static $n=0; return ++$n;}` would be unsound.
- `PureFunctionExecutor` runs approved functions in a persistent `php -n` subprocess with `disable_functions` covering process/filesystem/network/environment access, `open_basedir` confined to a throwaway worker dir, memory and execution-time caps, and a wall-clock timeout. Definitions are sent **per function** (not per dependency set) because sets overlap and re-`eval`ing a defined function is an uncatchable redeclare fatal. Every call is executed twice and a differing second result is refused as non-deterministic — a runtime backstop for gaps in the static analysis.
- Failures are classified `transient` (sandbox died/timed out — retried once, never blacklisted), `function` (non-deterministic, produced output, failed to define — function blacklisted), or `call` (threw, non-scalar result — this call only). Blacklisting on a transient failure would cascade to every dependent decoder.

### Dead-code elimination (`src/DeadCodeEliminator.php`, opt-in via `-u`)

Off by default (default output stays byte-identical). Runs as the final step of
`deobfuscate()` when the `Deobfuscator` is constructed with `$removeDeadCode`.
After the reducer inlines a decoder's output, the scaffolding is left behind
(`$q = "<base64 blob>";`, FOPO `$x = "b"; $x = "ba"; …` ladders, a
`$gz = "<binary>";` whose only use was inlined); this pass drops it. It also removes uncalled **pure** functions (decoder scaffolding left after their calls were inlined) — gated by `PurityAnalyzer`, so an unreferenced *impure* function (a possible dormant payload) is kept for the `-a` security pass, and function removal is skipped entirely when the file dispatches dynamically (`$$`, `$var()`, `call_user_func`/`create_function` with a computed callable, `function_exists`/`is_callable`).

Deliberately conservative — it is a readability pass over attacker code and must
never change behaviour. It removes ONLY a statement of the exact shape
`$plainVar = <expr>;` whose RHS is provably side-effect-free (literals,
variables, constants, pure operators — never a call/new/eval/include/assign/
closure) and whose variable is read *nowhere* in its scope (unused-variable
elimination, not full liveness). It analyses the file top level and each
function/method/closure body as independent scopes (a closure `use` and an
arrow function's captures count as reads of the enclosing scope, and a function's
`global $x` as a read of the top-level `$x`), pins by-ref
params and superglobals, and abandons a whole scope on the first sign that
variable identity is not statically knowable there: variable-variables,
`extract`/`compact`/`get_defined_vars`/`parse_str`, `eval`, `include`/`require`,
references, `global`, `$GLOBALS`, or a static local. Because an `eval` of code
that still shares the scope is a hazard, scopes with a residual `eval` are left
untouched. Fixture coverage: `tests/dead-code.txt`. Across a 400-file corpus
sample it cleaned ~40% of files (14k dead lines) with no behavioural errors.

### Eval-hook peeling (`src/EvalHook/`, opt-in via `-e`)

Off by default. The static pipeline reduces one layer of an `eval(decode(...))`
chain and stops; malware nests these dozens deep (FOPO, "wso"/b374k,
z5encrypt). `-e` runs the sample for real under the `php-eval-hook` extension
(`/Users/fioa8c/WORK/php-eval-hook`, rebuilt for PHP 8.4) with `eval()` hooked,
capturing every string passed to `eval()` *before* it executes, then feeds each
captured layer back through the normal static pipeline for readability. Output
is a series of `// ===== eval() layer N =====` sections.

Before running a sample, `EvalPeeler` rewrites legacy curly-brace string
offsets (`$s{$i}`, `$arr[0]{2}`) to the bracket form (`normalizeLegacyStringOffsets()`).
That syntax was removed in PHP 8.0, and the large FOPO / `file_get_contents(__FILE__)`
self-reading shell family is built from it, so under the sandbox's PHP 8 those
samples fatal at parse time and never reach their first `eval()`. The rewrite is
**byte-length preserving** (`{`→`[`, `}`→`]`, one char for one char) precisely
because these shells slice their own source by fixed byte offset — shifting a
byte would break the self-decode. It is token-based and conservative: only a `{`
directly following a variable or a closed access becomes an offset; a block `{`
(after `)`) or a string-interpolation brace is left alone, and any ambiguity
returns the source untouched so a bad rewrite is never executed. Measured effect
on a 40-file sample of curly-offset shells: layer capture 1 → 18.

`EvalPeeler` (`src/EvalHook/EvalPeeler.php`) owns the sandbox: a separate
`php -n` process, `open_basedir` confined to a throwaway per-run dir,
`disable_functions`/`disable_classes` covering process/network/write/env and
DB/socket/archive/phar, `allow_url_*` off, memory + time caps + a wall-clock
kill. Disabled builtins get benign no-op stubs (defined without `eval()`, so
they are not themselves captured as layers) so a sample keeps running to its
next `eval()` instead of fataling on a blocked call. File reads stay enabled
(self-decoding shells read `__FILE__`) but the jail limits them to the copied
sample. The extension path defaults next to the repo; override with the
`PHPDEOBF_EVALHOOK` environment variable. When the extension is unavailable the
CLI prints a note to stderr and falls back to static-only output. `bin/evalpeel.php`
is a standalone CLI wrapper around the same library (`bin/lib/evalpeel.php`).

### Variable renaming (`src/VariableRenamer.php`, opt-in via `-r`)

Off by default (default output stays byte-identical). Runs as the final step of
`deobfuscate()` (after dead-code elimination) when the `Deobfuscator` is
constructed with `$renameVars`. It gives an obfuscated-looking variable a
readable name **only** when the code proves what the variable is about — never a
sequential `$var1`, which merely trades one meaningless name for another. A
variable with no evidence, or one whose name already reads clearly, is left
exactly as found.

Evidence (first assignment/use wins per name): a **source** assignment
(`$x = $_POST['cmd']` → `$post_cmd`, `getenv('K')` → `env_k`,
`base64_decode(...)`/gz*/rot13/hex2bin → `$decoded`, `file_get_contents(...)` →
`$contents`, `explode(...)` → `$parts`); a **value** that is a real PHP function
name (`$x = "system"` → `$fn_system`); or a **role** (the callable argument of
`call_user_func`/`array_map`/… → `$callback`, a variable called as a function
`$x(...)` → `$fn`, a `for` counter → `$i`, a `.=` accumulator → `$buf`).
`looksObfuscated()` gates which original names are eligible (homoglyph soup,
hex-ish handles, mixed letter/digit gibberish, consonant-run gibberish).

Like `DeadCodeEliminator` it is a conservative readability pass that must never
change behaviour. It renames within one scope at a time (file top level, each
named function/method body) and **abandons the whole scope** on the first sign a
variable's identity is name-bound or invisible: variable-variables (`$$x`),
`$GLOBALS`, `global`, `extract`/`compact`/`get_defined_vars`/`parse_str`, or a
closure/arrow function (which capture enclosing variables *by name*). Nested
closure and arrow bodies are never renamed. New names are collision-checked
against every variable already present in the scope, so two distinct variables
are never merged (`$decoded` present ⇒ the new one becomes `$decoded2`). Because
it runs on the reduced AST, a `$$k` the reducer already resolved to a concrete
`$name` is renamed consistently with every other occurrence; only a `$$k` still
unresolved at the end is a hazard. Fixture coverage: `tests/rename-vars.txt`.

### z5encrypt disassembly (`src/Z5/`, opt-in via `-z`)

Off by default. z5encrypt turns each function into bytecode plus a small virtual
machine (`while` + `switch`) that runs it, so the normal pipeline can only show the
machine. `-z` rewrites the **original source** first and passes the result to the
normal pipeline. It only reads bytes: nothing from the sample is executed.

- `Disassembler` is the entry point: `rewrite()` returns the new source, or null if
  nothing was replaced, and `notes()` says what was left out (the CLI prints them to stderr).
- `Machine` recognises the loop, its handlers, name tables and the role of each variable.
  Operation numbers and names differ per file, so nothing is matched by number or name.
- `Program` splits the bytecode into instructions and decrypts the constants. Each one
  carries its own AES-128-ECB key.
- `Unlocker` computes the key of the second program, which replaces the first. The key is a
  hash of the function's own source lines, so a reformatted or edited sample loses it;
  then only the first program is shown, with a note.
- `Lifter` specialises each handler's AST with the decoded operands and follows the
  jumps, including flattened ones whose target sits in a register. `Tidier` removes
  the leftover registers and jumps.

Anything not understood throws `UnsupportedProgram`: that function stays as written.
A memory-limit fatal cannot be caught, so sizes and steps are bounded beforehand
(`Program::MAX_*`, `Lifter::MAX_STEPS`/`MAX_KNOWN`, `Unlocker::affordable()`): a builtin
added to `Unlocker::PURE` whose result can outgrow its input needs a rule there.
Accepted differences from the machine are listed on the `Lifter` class. Needs the
`openssl` and `zlib` extensions. The output still has `goto`s and the packer's own
anti-debugging code. Coverage: `tests/z5-disassembler.php`, which builds harmless
programs for both known machine formats and compares their output before and after.

### Reducers

`Reducer` (interface in `src/Reducer.php`) declares which node classes it handles via `getNodeClasses()`. `AbstractReducer` (`src/Reducer/AbstractReducer.php`) implements this with reflection: **any method named `reduce<Anything>(SomeNode $node)` is auto-registered as the handler for `SomeNode`.** Each node class can only be claimed by one reducer — `ReducerVisitor::addReducer` and `FuncCallReducer::addReducer` both throw on conflict. To add support for a new node type, add a `reduce*` method on the appropriate reducer (or add a new reducer in `Deobfuscator::__construct`).

Top-level reducers: `BinaryOpReducer`, `EvalReducer`, `FuncCallReducer`, `MagicReducer`, `UnaryReducer`, `MiscReducer`.

`BinaryOpReducer::reduceConcat` also joins known neighbours when the first operand is unknown: `$_GET["q"] . $t[1] . $t[2]` is `(… . $t[1]) . $t[2]`, so the last two operands are replaced by one literal. A single known piece is left as written, and pieces that are not all literals already are not joined past `MAX_JOINED_PIECES`, or a big value used on many lines would be copied into each. Fixture coverage: `tests/concat.txt`.

`MiscReducer::reduceNew` resolves `new $cls(...)` to `new ActualClass(...)` when the class expression provably holds a valid class identifier — obfuscators hide the revealing classes (`mysqli`, `ZipArchive`) behind a variable.

`MiscReducer::reduceArrayDimFetch` substitutes a proven scalar for a bare `$GLOBALS[...]` read (`$fn = $GLOBALS['hp']['o4'];` → `$fn = "openssl_decrypt";`), the lookup-table shape webshell dispatchers use. A bare read is only sound to replace where the parent provably takes the value, and the second pass has no parent attribute, so `ReducerVisitor::enterNode` tags child positions: `AttrName::READ_CONTEXT` on an `Assign` RHS, `BinaryOp` operands, non-by-ref `Array_` items, `Ternary` parts and `Echo_`/`Return_` expressions; `AttrName::LVALUE` on assignment/`++`/`unset`/`isset`/`empty`/`foreach`/destructuring targets, which wins because the Resolver's `AssignOp` rewrite shares one node between target and operand. Function-call arguments are never tagged (the callee's by-ref parameters are not knowable). Only a non-mutable `ScalarValue` qualifies: a `$GLOBALS[...]` write inside a branch/loop surfaces as the name `GLOBALS`, which `Resolver::setCurrentVarsMutable` now treats as "every global may have changed". Fixture coverage: `tests/globals.txt`.

### FuncCallReducer plugins

`FuncCallReducer` is itself a registry of `FunctionReducer` plugins (`src/Reducer/FuncCallReducer/`) keyed by lowercased PHP function name:

- `FileSystemCall` — file functions routed through the in-memory `League\Flysystem` filesystem owned by `Deobfuscator` (use `getFilesystem()` to seed inputs; `index.php` writes the source under `/var/www/html/<basename>`). Reads larger than `FileSystemCall::DEFAULT_MAX_INLINE_BYTES` (64 KiB, overridable via the `Deobfuscator` constructor's `$maxInlineFileBytes`; a negative value disables the cap) are **not** folded into a string literal — self-replicating malware does `file_get_contents(__FILE__)`, and inlining that buries the real code under repeated copies of the still-obfuscated source without revealing anything.
- `MiscFunctions` — functions that need access to the `Resolver` or `EvalReducer` (e.g. `create_function`, things that introspect scope). Also rewrites `constant("FOO")` into a plain `FOO` constant fetch; the *value* is deliberately not substituted, since host constants (`ABSPATH`, `DB_HOST`) are defined by the application, not this file.
- `PassThrough` — despite the name, this is the real pure-builtin whitelist: `execute()` calls `call_user_func_array($name, ...)`, so listed functions are actually evaluated. Add new safe-to-execute builtins here, and if the new builtin's output or running time can grow faster than its input (`pack` repeat counts, `sprintf` widths, `implode` of a big array, `similar_text`), add a pre-call bound in `guard()`: the post-hoc result-size check runs too late to stop a 2 GB allocation inside the builtin. Results are also refused when their total payload (not just item count) exceeds the cap, since the printer would otherwise emit it. (Separate from `PurityAnalyzer::PURE_BUILTINS`, which governs the `-x` sandbox and is deliberately broader.)

Reducers receive `ValRef[]` arguments; `Utils::refsToValues` unwraps them and `Utils::scalarToNode` converts return values back into AST nodes carrying a `ValRef` attribute.

### Value and variable model

- **`ValRef`** (`src/ValRef.php` + `src/ValRef/`) — abstract reference to a runtime value. Implementations: `ScalarValue`, `ArrayVal`, `ObjectVal`, `ByReference`, `GlobalVarArray`, `ResourceValue`, `UnknownValRef`. Supports mutability tracking — when a reducer can't prove a value won't change it throws `Exceptions\MutableValueException` / `BadValueException`, which `ReducerVisitor` swallows to skip the reduction.
- **Copies**: any by-value read that stores a value (assignment, array literal element, closure `use`, destructuring) must go through `Utils::copyValue`, because arrays and strings are modified in place. `ArrayVal::copy()` is lazy: elements are separated only when fetched. Fixture coverage: `tests/copies.txt`, `tests/element-writes.txt`.
- **`VarRef`** (`src/VarRef.php` + `src/VarRef/`) — abstract reference to a variable location: `LiteralName`, `ArrayAccessVariable`, `PropertyAccessVariable`, `UnknownVarRef`. Destructuring (`list()`/`[...]`) has no `VarRef` of its own: `Resolver::assignDestructured` copies every element first, then assigns each target like a plain assignment, with unmatched elements unknown. PHP 5 assigns right to left and PHP 7+ left to right, so anything that depends on the order (a repeated target, `list($i, $a[$i])`) is left unknown on purpose. A by-reference target (`[&$x] = $a`) becomes a reference to an unknown variable. Fixture coverage: `tests/destructuring.txt`.
- **Unknown code**: when `EvalReducer` cannot see the code of an `eval` or `include`, it calls `Resolver::forgetVariables()`. This is a deliberate compromise, not full soundness: malware runs `eval($_POST['c'])` and then keeps decoding itself with the same tables, so forgetting everything hides payloads. A value survives only if it is non-empty, the visible part of the code does not write to its variable, and the file uses it for decoding (`DecodingUses`: string/array offsets, hidden function or variable names, decoder arguments, fragments glued with no text between them). An `include` of a known local path that is not at hand only makes empty values uncertain. At the start of a loop, an `eval` or `include` anywhere in the body counts as unknown code. Fixture coverage: `tests/opaque-eval.txt`.
- **Code in calls**: before PHP 8, `assert($string)` and `preg_replace('/x/e', $code, …)` run code in the current scope, so `Resolver::codeRunBy` treats them like an `eval` that is not visible, except an `assert` of an obvious test (`$n > 1`, `is_string($x)`). When the string is known and is a single `eval(...)`, `MiscFunctions::openAssert` opens it and keeps the `assert()` around it; PHP runs only the first expression of the string, so anything longer stays as written. An operand that may not run (`$ok && eval(...)`) is still visited when running code is all it does, or the payload would stay hidden; `Resolver::forgetConditionalCode` then makes uncertain what the opened code writes. Not covered: a pattern whose value is unknown. Fixture coverage: `tests/code-in-calls.txt`.
- **Operands that may not run** (`&&`, `||`, `??`, `? :`): `Resolver::skipConditionalOperand` visits an operand that writes only plain variables, so its code is reduced. The old values come back for the other arm, and the written variables are uncertain after the whole expression. An operand that writes through an array, object or reference, defines a constant or does something unanalysable is left as written. Fixture coverage: `tests/conditional-expressions.txt`.
- **`global $x`**: a function body is visited where it is declared but runs where it is called, so `GlobalEffects` collects beforehand which globals each function writes (directly or through its callees). `global $x` binds a *copy*, so visiting a declaration changes nothing; a call that stays in the output makes the globals it may write unknown (an unknown callee may be any function); a call to a function whose own body writes a global is never inlined. Inside a declared body an imported global is only trusted when no function writes it and every top-level write comes before both the declaration and the first call. A body being inlined uses the current value instead, so the result of an inlining that read a global is only cached per enclosing declared body. Not covered: `$GLOBALS['x']` inside functions, `global $$x`, destructors and autoloaders, and top-level calls or writes whose name is only known at run time. Fixture coverage: `tests/global-statement.txt`.
- **By-reference writes**: a call that stays in the output makes its by-reference arguments unknown (`Resolver::forgetWrittenBy`, fed by `GlobalEffects::writtenArguments`): builtins by reflection (`sort($z)`, `preg_match(..., $m)`), and the file's own functions, closures and methods by their declaration. Functions that only move the internal pointer (`end`, `reset`) keep their argument. A builtin is not evaluated when a by-reference argument is passed, or the write would vanish with the call. `foreach ($a as &$x)` makes `$a` unknown until it is replaced, which also covers later writes through `$x`. Not covered: methods of classes the file does not declare, and functions whose name is not known. Fixture coverage: `tests/references.txt`.
- **Array functions**: `array_push`, `array_pop`, `array_shift`, `array_unshift` and `array_splice` are applied to a known array (`Resolver::modifyArray`, `ArrayVal::modify`), because malware assembles function names with them. The call stays in the output; only the tracked value changes. This needs a call that is a whole statement or all that one assigns (`AttrName::STATEMENT_CALL`), since `$a and array_pop($z)` may not run; elements may be unknown. What the call returns is kept in `AttrName::CALL_RESULT`, not `VALUE`, or a reducer would replace the call. Anything else falls back to forgetting the argument. `sort()` and the like are not computed. Fixture coverage: `tests/array-functions.txt`.
- **Constants the file does not define**: `Barewords` decides whether such a name is text without quotes, which PHP 5 and 7 read as its own name and obfuscators rely on (`$f = strrev;`, `'x' ^ Gsb9Nw`), or a constant of the application (`DB_HOST`, `ABSPATH`), which stays unknown. A name with a lowercase letter is text; a name in capitals is text only if the file mixes unquoted names and string literals in a bitwise operation. A name that the file defines anywhere, even with an unknown value, is never text. Constants of PHP itself that describe the machine (`PHP_OS`, `PHP_VERSION`, build paths, library versions) are unknown too (`Resolver::isHostConstant`), except `DIRECTORY_SEPARATOR`, `PATH_SEPARATOR`, `PHP_EOL` and `PHP_INT_*`, which decoders need. Fixture coverage: `tests/constants.txt`.
- **`Scope`** holds variable map + superglobals + parent link. Cloning a scope deep-clones values so speculative branches don't pollute state.
- **`AttrName`** centralises the node attribute keys (`VALUE`, `REDUCED_FROM`, `IN_EXPR_STMT`).

### Fake nodes

`EvalBlock` and `MaybeStmtArray` are synthetic `Expr` subclasses used internally — `EvalBlock` carries reduced `eval()` output through the tree until `ExtendedPrettyPrinter` emits it; `MaybeStmtArray` lets a reducer optimistically return statements that only get expanded when the parent context is a `Stmt\Expression`. Neither should appear in final output.

## Tests

Tests live in `tests/*.txt` as plain-text fixtures. Each file contains repeated `INPUT` / `OUTPUT` blocks separated by those literal lines. The runner prepends `<?php\n` to each input and compares the pretty-printed deobfuscation against `<?php\n\n` + the expected output. To add a test, append a new `INPUT` / `OUTPUT` pair to the relevant file (`reducers.txt`, `variables.txt`, `goto-tests.txt`, `filesystem.txt`).

A test may include an `OPTIONS` block (same INPUT/OUTPUT delimiter style, placed **after** the case's `OUTPUT` block - the runner attaches an `OPTIONS` block to the case it follows) listing per-case flags: `execute-pure` constructs the `Deobfuscator` with pure-function execution enabled, `remove-dead-code` enables the `-u` pass, `rename-vars` enables the `-r` pass (they can be combined in one block, one per line), and `max-inline-file=<bytes>` sets the file-read inlining cap so a fixture can exercise it without a huge input; `max-builtin-bytes=<n>` / `max-builtin-items=<n>` lower `PassThrough`'s result-size caps the same way (see the tail of `tests/robustness.txt`). See `tests/pure-exec.txt`, which covers both a decoder that must reduce and impure functions that must be left intact, and `tests/rename-vars.txt` for evidence-driven renaming and its hazard bails.

When a fixture fails the runner prints the expected vs. got bodies prefixed with `[]:` per line — it does not stop on first failure. Any PHP warning/notice/deprecation raised while a case runs also fails it (`failed (diagnostics)`): on the CLI such output would land on stdout inside the deobfuscated source.

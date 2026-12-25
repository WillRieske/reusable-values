# Mutation survivors in `src/Core`

Last run: `docker compose run --rm -T php composer mutate` (Infection 0.32.6), covering all of `reusable-values/src/Core`,
including `CsvCell.php`, which has no survivor. The run generated 480 mutants: 462 were killed, 17 survived (listed below) and 1 had a syntax error. The covered
code score (MSI) is 96 percent.

**Repeat the run after every change in `reusable-values/src/Core`**, and update this file in the same commit: the line numbers
below move when a file changes, and a new rule has no mutation run until you make one. Run it in the `php` container; it
needs no test site.

Every survivor below is a mutant that changes no behavior a caller can observe. Any survivor that showed a real gap
got a test instead, and is not listed.

## Equivalent mutants

| File and line | Mutation | Why no test can tell it apart |
|---|---|---|
| `Fields.php:32` | `UnwrapArrayUnique` | Without `array_unique`, a repeated key is visited twice and assigns the same `$out` key again. The first assignment fixes its position, so the result is identical. |
| `Inclusion.php:37` | `TrueValue` | `$visited` is only read with `isset`, which is true for `false` too. |
| `LabelRules.php:49` | `CastString` | `preg_replace` returns null only when it fails. This pattern has no `u` flag and no backtracking, so it cannot fail, and the cast is there for PHPStan. |
| `Limits.php:169` | `CastArray` | `foreach` over a `stdClass` visits the same public properties as over its array cast. |
| `Limits.php:170` | `CastString` | PHP turns a numeric-string array key into an integer anyway, so the cast changes nothing. |
| `Name.php:23` | `PregMatchRemoveFlags` | The `D` flag only matters for `$`, and the pattern ends with `\z`. The flag is kept as a statement of intent. |
| `RangeBelow.php:32` | `CastInt` | `strict_types` does not apply to arithmetic: PHP converts the numeric string in `$value - $below` itself. The cast stays for readers and for PHPStan. |
| `ShortcodeText.php:44` | `IncrementInteger` | The offset of capture group 1 equals the match offset, whether the group is empty or holds an extra bracket. |
| `ShortcodeText.php:83` | `TrueValue` | `$names` is only used for its keys. |
| `ShortcodeText.php:99` (two) | `Coalesce` | The three quote alternatives exclude each other, so at most one of the groups is not null and the order of the `??` chain cannot matter. |
| `Validator.php:221` (two) | `IncrementInteger`, `DecrementInteger` | The `?? 200` fallback can't be reached: `Limits` always sets `maxLength` for short text, and its constructor is private. |
| `Validator.php:238` (two) | `IncrementInteger`, `DecrementInteger` | Same, for the `?? 10000` fallback of formatted text. |
| `Validator.php:231` (two) | `BitwiseOr` | The decoded text is only tested for being empty after trimming. Quote entities decode to a non-blank character or stay as non-blank text, and invalid bytes are refused earlier as `not_text`, so the flags can't change the answer. |

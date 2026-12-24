# Mutation survivors in `src/Core`

Last run: `docker compose run --rm -T php composer mutate` (Infection 0.32.6), covering all of `reusable-values/src/Core`.
Every survivor below is a mutant that changes no behavior a caller can observe. Any survivor that showed a real gap
got a test instead, and is not listed.

## Equivalent mutants

| File and line | Mutation | Why no test can tell it apart |
|---|---|---|
| `Fields.php:32` | `UnwrapArrayUnique` | Without `array_unique`, a repeated key is visited twice and assigns the same `$out` key again. The first assignment fixes its position, so the result is identical. |
| `Inclusion.php:37` | `TrueValue` | `$visited` is only read with `isset`, which is true for `false` too. |
| `Limits.php:147` | `CastArray` | `foreach` over a `stdClass` visits the same public properties as over its array cast. |
| `Limits.php:148` | `CastString` | PHP turns a numeric-string array key into an integer anyway, so the cast changes nothing. |
| `Name.php:23` | `PregMatchRemoveFlags` | The `D` flag only matters for `$`, and the pattern ends with `\z`. The flag is kept as a statement of intent. |
| `RangeBelow.php:32` | `CastInt` | `strict_types` does not apply to arithmetic: PHP converts the numeric string in `$value - $below` itself. The cast stays for readers and for PHPStan. |
| `ShortcodeText.php:44` | `IncrementInteger` | The offset of capture group 1 equals the match offset, whether the group is empty or holds an extra bracket. |
| `ShortcodeText.php:83` | `TrueValue` | `$names` is only used for its keys. |
| `ShortcodeText.php:99` (two) | `Coalesce` | The three quote alternatives exclude each other, so at most one of the groups is not null and the order of the `??` chain cannot matter. |
| `Validator.php:218` (two) | `IncrementInteger`, `DecrementInteger` | The `?? 200` fallback can't be reached: `Limits` always sets `maxLength` for short text, and its constructor is private. |
| `Validator.php:235` (two) | `IncrementInteger`, `DecrementInteger` | Same, for the `?? 10000` fallback of formatted text. |
| `Validator.php:228` (two) | `BitwiseOr` | The decoded text is only tested for being empty after trimming. Quote entities decode to a non-blank character or stay as non-blank text, and invalid bytes are refused earlier as `not_text`, so the flags can't change the answer. |

"""Validate PSR-4 namespaces, strict_types, four-layer boundaries and the dependency floor.

Rules come from ADR 0004: D1 for the four unidirectional layers and D10 / Resolved
decision 5 for the runtime dependency floor (PHP built-ins and approved Psr\\ interfaces
only). Both are enforced here because a rule that only exists in prose is not enforced at all.

`--self-test` runs deliberately broken samples for every layer edge, inline FQCN extraction,
and the dependency floor alongside clean samples, so the rules are proven to fire rather
than assumed to. It reads no files and is safe to run in CI before the real scan.

Exit codes: 0 clean, 1 violations or a failed self-test.
"""
from pathlib import Path
import re
import sys

ROOT = Path(__file__).resolve().parents[1]

STRICT_RE = re.compile(r'declare\s*\(\s*strict_types\s*=\s*1\s*\)\s*;')
NAMESPACE_RE = re.compile(r'^\s*namespace\s+([A-Za-z0-9_\\]+)\s*;', re.MULTILINE)
USE_RE = re.compile(r'^\s*use\s+(?:function\s+|const\s+)?\\?([A-Za-z0-9_\\]+)', re.MULTILINE)
FQCN_RE = re.compile(r'(?<![A-Za-z0-9_\\])\\([A-Za-z_][A-Za-z0-9_]*(?:\\[A-Za-z_][A-Za-z0-9_]*)+)')
STRING_LITERAL_RE = re.compile(r"'(?:\\.|[^'\\])*'|\"(?:\\.|[^\"\\])*\"", re.DOTALL)
BLOCK_COMMENT_RE = re.compile(r'/\*.*?\*/', re.DOTALL)
LINE_COMMENT_RE = re.compile(r'(^|[^:])//[^\n]*', re.MULTILINE)

# ADR 0004 (D10 / Resolved decision 5): the only namespaces app/ and extensions/ may import by name.
APPROVED_NAMESPACE_PREFIXES = ('QuestionAnswer\\', 'Psr\\')

INTERNAL_LAYERS = ('QuestionAnswer\\Core', 'QuestionAnswer\\Modules', 'QuestionAnswer\\Extensions')


def strip_comments(source: str) -> str:
    without_blocks = BLOCK_COMMENT_RE.sub('', source)
    return LINE_COMMENT_RE.sub(r'\1', without_blocks)


def collect_references(code: str) -> list[str]:
    without_strings = STRING_LITERAL_RE.sub('', code)
    refs: list[str] = []
    for match in USE_RE.finditer(without_strings):
        refs.append(match.group(1).lstrip('\\'))
    for match in FQCN_RE.finditer(without_strings):
        refs.append(match.group(1).lstrip('\\'))
    return refs


def matches_prefix(reference: str, prefixes: tuple[str, ...]) -> bool:
    return any(
        reference == prefix or reference.startswith(prefix + '\\')
        for prefix in prefixes
    )


def check_layer_rules(rel_parts: tuple[str, ...], refs: list[str]) -> list[str]:
    """Return the ADR 0004 violations for one file's path parts and referenced namespaces."""
    violations: list[str] = []
    if len(rel_parts) < 2:
        return violations

    top = rel_parts[0]
    layer = rel_parts[1] if top == 'app' else top

    for ref in refs:
        # A global name (no separator) is a PHP built-in class and always allowed.
        if '\\' not in ref:
            continue

        if not ref.startswith('QuestionAnswer\\'):
            if not ref.startswith(APPROVED_NAMESPACE_PREFIXES):
                violations.append(
                    f'must not depend on {ref}: only QuestionAnswer\\ and Psr\\ namespaces are '
                    f'approved (ADR 0004 D10 / Resolved decision 5)'
                )
            continue

        if top == 'app' and layer == 'Contracts':
            if matches_prefix(ref, INTERNAL_LAYERS):
                violations.append(f'Contracts must not depend on {ref}')

        elif top == 'app' and layer == 'Core':
            if matches_prefix(ref, ('QuestionAnswer\\Modules', 'QuestionAnswer\\Extensions')):
                violations.append(f'Core must not depend on {ref}')

        elif top == 'app' and layer == 'Modules':
            own_module = rel_parts[2] if len(rel_parts) >= 3 else ''
            if matches_prefix(ref, ('QuestionAnswer\\Core',)):
                violations.append(f'Module {own_module} must not depend on Core concrete class {ref}')
            elif matches_prefix(ref, ('QuestionAnswer\\Extensions',)):
                violations.append(f'Module {own_module} must not depend on extension {ref}')
            elif ref.startswith('QuestionAnswer\\Modules\\'):
                target_parts = ref.split('\\')
                if len(target_parts) >= 3 and target_parts[2] != own_module:
                    violations.append(f'Module {own_module} must not depend on sibling module {target_parts[2]} ({ref})')

        elif top == 'extensions':
            if matches_prefix(ref, ('QuestionAnswer\\Core', 'QuestionAnswer\\Modules')):
                violations.append(f'Extension must not depend on internal {ref}')

    return violations


# One deliberately broken sample per layer edge and the dependency floor, plus clean samples.
# Every entry states whether a violation is expected, so a rule that silently stops firing fails.
SELF_TEST_CASES: list[tuple[str, tuple[str, ...], list[str], bool]] = [
    ('Contracts importing Core', ('app', 'Contracts', 'Sample.php'),
     ['QuestionAnswer\\Core\\Kernel'], True),
    ('Contracts importing a module', ('app', 'Contracts', 'Sample.php'),
     ['QuestionAnswer\\Modules\\Content\\ContentService'], True),
    ('Contracts importing an extension', ('app', 'Contracts', 'Sample.php'),
     ['QuestionAnswer\\Extensions\\Acme\\Widget'], True),
    ('Core importing Modules', ('app', 'Core', 'Sample.php'),
     ['QuestionAnswer\\Modules\\Content\\Questions\\Question'], True),
    ('Core importing an extension', ('app', 'Core', 'Sample.php'),
     ['QuestionAnswer\\Extensions\\Acme\\Widget'], True),
    ('Module importing a Core concrete class', ('app', 'Modules', 'Content', 'Sample.php'),
     ['QuestionAnswer\\Core\\Container\\CompiledContainer'], True),
    ('Module importing an extension', ('app', 'Modules', 'Content', 'Sample.php'),
     ['QuestionAnswer\\Extensions\\Acme\\Widget'], True),
    ('Module importing a sibling module', ('app', 'Modules', 'Content', 'Sample.php'),
     ['QuestionAnswer\\Modules\\Search\\Indexer'], True),
    ('Extension importing Core', ('extensions', 'acme', 'Sample.php'),
     ['QuestionAnswer\\Core\\Kernel'], True),
    ('Extension importing a module', ('extensions', 'acme', 'Sample.php'),
     ['QuestionAnswer\\Modules\\Content\\ContentService'], True),
    ('Vendor library outside the dependency floor', ('app', 'Core', 'Sample.php'),
     ['Monolog\\Logger'], True),
    ('Clean Module file using contracts, Psr interfaces and a built-in global',
     ('app', 'Modules', 'Content', 'Sample.php'),
     ['QuestionAnswer\\Contracts\\Content\\ContentService', 'Psr\\Log\\LoggerInterface', 'DateTime'], False),
    ('Clean Core file using contracts and a Psr interface only',
     ('app', 'Core', 'Sample.php'),
     ['QuestionAnswer\\Contracts\\Cache\\CacheStore', 'Psr\\Container\\ContainerInterface'], False),
    ('Clean Contracts file using Psr interface and built-in global',
     ('app', 'Contracts', 'Sample.php'),
     ['Psr\\Clock\\ClockInterface', 'DateTimeImmutable'], False),
]

SOURCE_SELF_TEST_CASES: list[tuple[str, tuple[str, ...], str, bool]] = [
    ('Inline vendor FQCN without use statement', ('app', 'Core', 'Sample.php'),
     '<?php declare(strict_types=1); $log = new \\Monolog\\Logger("app");', True),
    ('Inline Psr FQCN and global built-in stay clean', ('app', 'Core', 'Sample.php'),
     '<?php declare(strict_types=1); $now = new \\DateTimeImmutable(); $c = \\Psr\\Log\\LogLevel::INFO;', False),
    ('String literal escape sequences do not false-positive as FQCNs', ('app', 'Contracts', 'Sample.php'),
     '<?php declare(strict_types=1); $a = "\\r\\n\\x00"; $b = "/[\\x00-\\x1F\\x7F]/";', False),
]


def run_self_test() -> None:
    failures: list[str] = []
    for name, parts, refs, expect_violation in SELF_TEST_CASES:
        violations = check_layer_rules(parts, refs)
        if expect_violation and not violations:
            failures.append(f'{name}: expected a violation, got none')
        elif not expect_violation and violations:
            failures.append(f'{name}: expected a clean result, got {violations}')

    for name, parts, source, expect_violation in SOURCE_SELF_TEST_CASES:
        refs = collect_references(strip_comments(source))
        violations = check_layer_rules(parts, refs)
        if expect_violation and not violations:
            failures.append(f'{name}: expected a violation, got none')
        elif not expect_violation and violations:
            failures.append(f'{name}: expected a clean result, got {violations}')

    if failures:
        for failure in failures:
            print(f'ERROR: self-test {failure}', file=sys.stderr)
        raise SystemExit(1)

    total = len(SELF_TEST_CASES) + len(SOURCE_SELF_TEST_CASES)
    print(f'Self-test passed: {total} cases cover every layer rule, inline FQCNs and the dependency floor.')


def main() -> None:
    if '--self-test' in sys.argv[1:]:
        unknown = [a for a in sys.argv[1:] if a != '--self-test']
        if unknown:
            print(f'ERROR: unknown argument(s): {", ".join(unknown)}', file=sys.stderr)
            raise SystemExit(1)
        run_self_test()
        return

    errors: list[str] = []
    checked_php = 0

    for base_name in ('app', 'config', 'resources', 'extensions'):
        base_dir = ROOT / base_name
        if not base_dir.is_dir():
            continue

        for php_file in sorted(base_dir.rglob('*.php')):
            checked_php += 1
            rel = php_file.relative_to(ROOT)
            raw = php_file.read_text(encoding='utf-8')
            code = strip_comments(raw)

            if not STRICT_RE.search(code):
                errors.append(f'{rel}: missing declare(strict_types=1);')

            if base_name == 'app':
                ns_match = NAMESPACE_RE.search(code)
                expected_ns = 'QuestionAnswer'
                if len(rel.parts) > 2:
                    expected_ns += '\\' + '\\'.join(rel.parts[1:-1])
                if not ns_match:
                    errors.append(f'{rel}: missing namespace declaration (expected {expected_ns})')
                elif ns_match.group(1) != expected_ns:
                    errors.append(f'{rel}: namespace {ns_match.group(1)} does not match PSR-4 path ({expected_ns})')

            if base_name in ('app', 'extensions'):
                refs = collect_references(code)
                for violation in check_layer_rules(rel.parts, refs):
                    errors.append(f'{rel}: {violation}')

    if errors:
        for err in errors:
            print(f'ERROR: {err}', file=sys.stderr)
        raise SystemExit(1)

    print(f'Validated {checked_php} PHP files; PSR-4 namespaces, strict_types, four-layer boundaries and the dependency floor are clean.')


if __name__ == '__main__':
    main()

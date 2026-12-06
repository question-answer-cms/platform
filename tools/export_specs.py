"""Generate the Spec Kit export under specs/ from the task ledger.

`backlog/tasks.json` is the authoritative plan (ADR 0007 D1); `specs/NNN-name/tasks.md`
is the projection Colnera imports. This script writes that projection, so a task is
described once and the export cannot drift from it.

Usage
-----
    python3 tools/export_specs.py           # rewrite every specs/*/tasks.md
    python3 tools/export_specs.py --check   # exit 1 if a committed file differs

The script uses the standard library only and needs no network.

What comes from where
---------------------
- Everything in a task block comes from the ledger: `spec_id`, `labels`, `title`,
  `acceptance`, `allowed_paths`, `references`, `good_first_task`, and `depends_on`.
- The heading and file comment come from the milestone folder: the `# ...` line in
  `spec.md` plus the literal ` — Tasks`, and the folder name itself.

Dependencies are rendered in the two lines Colnera understands (see
`tools/validate_specs.py`): a dependency inside the same milestone folder becomes
`**Needs:** T###.`, and one from an earlier folder becomes `**Builds on:** NNN/T###.`,
in the order the ledger lists them.

Checklist state
---------------
A task is exported unchecked unless the ledger entry carries `"completed": true`.
Completion is tracked on the Colnera board, not in the ledger, so this is opt-in and
no current task sets it.
"""
from pathlib import Path
import json
import re
import sys

ROOT = Path(__file__).resolve().parents[1]
SPECS_DIR = ROOT / 'specs'
BACKLOG_FILE = ROOT / 'backlog' / 'tasks.json'

FOLDER_RE = re.compile(r'^(\d{3})-([a-z0-9-]+)$')
MILESTONE_CODE_RE = re.compile(r'\*\*Milestone code:\*\*\s+`([^`]+)`')
H1_RE = re.compile(r'^#\s+(.+)$', re.MULTILINE)
EM_DASH = '\u2014'


def fail(message: str) -> None:
    print(f'ERROR: {message}', file=sys.stderr)
    raise SystemExit(1)


def load_tasks() -> list[dict]:
    if not BACKLOG_FILE.is_file():
        fail(f'{BACKLOG_FILE.relative_to(ROOT)} does not exist')
    try:
        tasks = json.loads(BACKLOG_FILE.read_text(encoding='utf-8'))
    except json.JSONDecodeError as error:
        fail(f'{BACKLOG_FILE.relative_to(ROOT)} is not valid JSON: {error}')
    return tasks


def milestone_folders() -> dict[str, dict]:
    """Map a milestone code to `{number, name, path, heading}` from specs/*/spec.md."""
    if not SPECS_DIR.is_dir():
        fail('specs/ directory does not exist')
    folders: dict[str, dict] = {}
    for folder in sorted(p for p in SPECS_DIR.iterdir() if p.is_dir()):
        match = FOLDER_RE.match(folder.name)
        if not match:
            fail(f'Invalid Spec Kit folder name: {folder.name}')
        spec_file = folder / 'spec.md'
        if not spec_file.is_file():
            fail(f'Missing {spec_file.relative_to(ROOT)}')
        spec_text = spec_file.read_text(encoding='utf-8')
        code_match = MILESTONE_CODE_RE.search(spec_text)
        if not code_match:
            fail(f'{spec_file.relative_to(ROOT)} must state its **Milestone code:**')
        heading_match = H1_RE.search(spec_text)
        if not heading_match:
            fail(f'{spec_file.relative_to(ROOT)} must start with a level-1 heading')
        code = code_match.group(1)
        if code in folders:
            fail(f'Duplicate milestone code {code} in specs/')
        folders[code] = {
            'number': match.group(1),
            'name': folder.name,
            'path': folder / 'tasks.md',
            'heading': heading_match.group(0).strip(),
        }
    if not folders:
        fail('No milestone folders found under specs/')
    return folders


def render_task(task: dict, info: dict[str, dict], all_ids: set[str]) -> list[str]:
    """Render one task block as tasks.md lines."""
    spec_id = task['spec_id']
    labels = ' '.join(f'[{label}]' for label in task.get('labels', []))
    prefix = f'- [{"x" if task.get("completed") else " "}] {spec_id}'
    if labels:
        prefix += f' {labels}'
    lines = [f'{prefix} {task["title"]} (`{task["id"]}`)',
             f'  - **Done when:** {task["acceptance"]}',
             '  - **Allowed paths:** ' + ', '.join(f'`{p}`' for p in task['allowed_paths']),
             '  - **References:** ' + ', '.join(f'`{r}`' for r in task.get('references', []))]

    if task.get('good_first_task'):
        lines.append(f'  - **Good first task:** {task["good_first_task"]}')

    needs = []
    builds_on = []
    for dep in task.get('depends_on', []):
        if dep not in all_ids:
            fail(f'{task["id"]} depends on unknown task {dep}')
        dep_info = info[dep]
        if dep_info['number'] == info[task['id']]['number']:
            needs.append(dep_info['spec_id'])
        else:
            builds_on.append(f'{dep_info["number"]}/{dep_info["spec_id"]}')
    if needs:
        lines.append('  - **Needs:** ' + ', '.join(needs) + '.')
    if builds_on:
        lines.append('  - **Builds on:** ' + ', '.join(builds_on) + '.')
    return lines


def render_all() -> dict[Path, str]:
    tasks = load_tasks()
    folders = milestone_folders()

    by_id: dict[str, dict] = {}
    for task in tasks:
        task_id = task.get('id')
        if not isinstance(task_id, str) or not task_id:
            fail('backlog/tasks.json contains a task without a string id')
        if task_id in by_id:
            fail(f'Duplicate ledger id {task_id}')
        by_id[task_id] = task

    spec_ids = [task.get('spec_id') for task in tasks]
    if any(not isinstance(s, str) or not s for s in spec_ids):
        fail('every ledger task needs a spec_id; run the export once on a migrated ledger')
    if len(set(spec_ids)) != len(spec_ids):
        fail('spec_id values must be unique')

    if set(by_id) != {t['id'] for t in tasks}:
        fail('ledger ids are not unique')

    for task in tasks:
        if task.get('milestone') not in folders:
            fail(f'{task["id"]} has milestone {task.get("milestone")!r}, which matches no specs/ folder')

    info = {
        task['id']: {
            'number': folders[task['milestone']]['number'],
            'spec_id': task['spec_id'],
        }
        for task in tasks
    }

    if any(not isinstance(t.get('spec_order'), int) for t in tasks):
        fail('every ledger task needs an integer spec_order; run the export once on a migrated ledger')

    rendered: dict[Path, str] = {}
    for code, folder in folders.items():
        members = sorted((t for t in tasks if t.get('milestone') == code),
                         key=lambda t: t['spec_order'])
        lines = [f'<!-- specs/{folder["name"]}/tasks.md -->',
                 f'{folder["heading"]} {EM_DASH} Tasks',
                 '']
        for task in members:
            lines.extend(render_task(task, info, set(by_id)))
        rendered[folder['path']] = '\n'.join(lines) + '\n'

    unplaced = [t['id'] for t in tasks if t.get('milestone') not in folders]
    if unplaced:
        fail(f'tasks with no milestone folder: {unplaced}')
    return rendered


def main() -> None:
    check = '--check' in sys.argv[1:]
    unknown = [a for a in sys.argv[1:] if a != '--check']
    if unknown:
        fail(f'unknown argument(s): {", ".join(unknown)}')

    rendered = render_all()
    changed: list[str] = []
    for path, content in rendered.items():
        rel = path.relative_to(ROOT).as_posix()
        current = path.read_text(encoding='utf-8') if path.is_file() else None
        if current == content:
            continue
        changed.append(rel)
        if not check:
            path.write_text(content, encoding='utf-8')

    if check:
        if changed:
            print('ERROR: the Spec Kit export is out of date; run python3 tools/export_specs.py',
                  file=sys.stderr)
            for rel in changed:
                print(f'  stale: {rel}', file=sys.stderr)
            raise SystemExit(1)
        print(f'Spec Kit export is current: {len(rendered)} files match backlog/tasks.json.')
        return

    if changed:
        print(f'Regenerated {len(changed)} of {len(rendered)} Spec Kit files: {", ".join(changed)}')
    else:
        print(f'Regenerated {len(rendered)} Spec Kit files; nothing changed.')


if __name__ == '__main__':
    main()

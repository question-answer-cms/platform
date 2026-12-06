"""Validate GitHub Spec Kit folders under specs/ for Colnera plan import.

Also cross-checks the export against backlog/tasks.json: the backlog is the task
ledger and specs/ is its Colnera projection, so a task, its dependencies and its
milestone may not differ between the two. Drift fails CI instead of being
discovered at import time.

Colnera turns a `**Needs:**` line into board dependencies only between tasks of
the same feature folder; a reference to another folder is dropped and listed in
the import summary. So dependencies are written in two lines:

- `**Needs:** T017, T018.` names tasks in the same folder (imported as dependencies);
- `**Builds on:** 001/T004, 002/T021.` names tasks in earlier folders. Colnera keeps
  it as description text; milestone order is what enforces it.

A reference to a later folder is refused, because milestones open in order and such
a task could never become ready.
"""
from pathlib import Path
import json
import re
import sys

ROOT = Path(__file__).resolve().parents[1]
SPECS_DIR = ROOT / 'specs'
BACKLOG_FILE = ROOT / 'backlog' / 'tasks.json'

FOLDER_RE = re.compile(r'^(\d{3})-[a-z0-9-]+$')
TASK_RE = re.compile(r'^- \[( |x)\] (T\d{3,4})\s+(.+)$')
NEEDS_RE = re.compile(r'^\s+-\s+\*\*Needs:\*\*\s+(.+?)\.?\s*$')
BUILDS_ON_RE = re.compile(r'^\s+-\s+\*\*Builds on:\*\*\s+(.+?)\.?\s*$')
# Any other line Colnera would read as a dependency line (contracts/spec-kit-format.md).
COLNERA_DEP_RE = re.compile(r'^\s*(?:[-*]\s+)?(?:\*\*)?(?:Needs|Depends on)(?:\*\*)?\s*:', re.IGNORECASE)
ID_RE = re.compile(r'^T\d{3,4}$')
QUALIFIED_ID_RE = re.compile(r'^(\d{3})/(T\d{3,4})$')
BACKLOG_ID_RE = re.compile(r'\(`?([A-Z0-9]+-\d{3})`?\)')
MILESTONE_RE = re.compile(r'\*\*Milestone code:\*\*\s+`([^`]+)`')


def fail(message: str) -> None:
    print(f'ERROR: {message}', file=sys.stderr)
    raise SystemExit(1)


def check_export() -> None:
    """Fail when a committed tasks.md differs from what tools/export_specs.py generates."""
    sys.dont_write_bytecode = True
    import export_specs

    stale: list[str] = []
    rendered = export_specs.render_all()
    for path, content in rendered.items():
        rel = path.relative_to(ROOT).as_posix()
        current = path.read_text(encoding='utf-8') if path.is_file() else None
        if current != content:
            stale.append(rel)
    if stale:
        fail('the Spec Kit export is out of date; run python3 tools/export_specs.py. '
             'Stale files: ' + ', '.join(stale))
    print(f'Spec Kit export is current: {len(rendered)} files match the generated output.')


def load_backlog() -> dict[str, dict]:
    if not BACKLOG_FILE.is_file():
        fail(f'{BACKLOG_FILE.relative_to(ROOT)} does not exist')
    try:
        tasks = json.loads(BACKLOG_FILE.read_text(encoding='utf-8'))
    except json.JSONDecodeError as error:
        fail(f'{BACKLOG_FILE.relative_to(ROOT)} is not valid JSON: {error}')
    ids = [task.get('id') for task in tasks]
    if any(not isinstance(task_id, str) or not task_id for task_id in ids):
        fail(f'{BACKLOG_FILE.relative_to(ROOT)} contains a task without a string id')
    duplicates = {task_id for task_id in ids if ids.count(task_id) > 1}
    if duplicates:
        fail(f'Duplicate backlog ids: {sorted(duplicates)}')
    return {task['id']: task for task in tasks}


def split_refs(text: str) -> list[str]:
    return [d.strip().rstrip('.') for d in text.split(',') if d.strip()]


def main() -> None:
    if not SPECS_DIR.is_dir():
        fail('specs/ directory does not exist')

    milestones = sorted(p for p in SPECS_DIR.iterdir() if p.is_dir())
    if not milestones:
        fail('No milestone folders found under specs/')

    folder_of: dict[str, str] = {}       # task id -> folder number
    milestone_of: dict[str, str] = {}    # folder number -> milestone code
    location: dict[str, str] = {}        # task id -> file:line for messages
    needs: dict[str, list[str]] = {}     # same-folder references
    builds_on: dict[str, list[tuple[str, str]]] = {}  # (folder number, task id)
    spec_refs: dict[str, list[str]] = {}
    unticked = 0
    ticked = 0

    for folder in milestones:
        folder_match = FOLDER_RE.match(folder.name)
        if not folder_match:
            fail(f'Invalid Spec Kit folder name: {folder.name}')
        number = folder_match.group(1)

        spec_file = folder / 'spec.md'
        tasks_file = folder / 'tasks.md'
        if not spec_file.is_file():
            fail(f'Missing {spec_file.relative_to(ROOT)}')
        if not tasks_file.is_file():
            fail(f'Missing {tasks_file.relative_to(ROOT)}')
        milestone_match = MILESTONE_RE.search(spec_file.read_text(encoding='utf-8'))
        if not milestone_match:
            fail(f'{spec_file.relative_to(ROOT)} must state its **Milestone code:**')
        milestone_of[number] = milestone_match.group(1)

        current_id: str | None = None
        for lineno, raw_line in enumerate(tasks_file.read_text(encoding='utf-8').splitlines(), start=1):
            where = f'{tasks_file.relative_to(ROOT)}:{lineno}'
            task_match = TASK_RE.match(raw_line)
            if task_match:
                state, task_id, rest = task_match.groups()
                if task_id in folder_of:
                    fail(f'Duplicate task ID {task_id} at {where}')
                folder_of[task_id] = number
                location[task_id] = where
                needs[task_id] = []
                builds_on[task_id] = []
                spec_refs[task_id] = BACKLOG_ID_RE.findall(rest)
                current_id = task_id
                if state == 'x':
                    ticked += 1
                else:
                    unticked += 1
                continue

            needs_match = NEEDS_RE.match(raw_line)
            builds_match = BUILDS_ON_RE.match(raw_line)
            if needs_match or builds_match:
                if current_id is None:
                    fail(f'Dependency line without preceding task at {where}')
                deps = split_refs((needs_match or builds_match).group(1))
                if not deps:
                    fail(f'Empty dependency list for {current_id} at {where}')
                for dep in deps:
                    if needs_match:
                        if not ID_RE.match(dep):
                            fail(f'"{dep}" in **Needs:** of {current_id} at {where} must be a task of the same '
                                 f'folder (T###); put tasks of earlier folders in **Builds on:** as NNN/T###')
                        needs[current_id].append(dep)
                    else:
                        qualified = QUALIFIED_ID_RE.match(dep)
                        if not qualified:
                            fail(f'"{dep}" in **Builds on:** of {current_id} at {where} must be NNN/T###')
                        builds_on[current_id].append((qualified.group(1), qualified.group(2)))
                continue

            if COLNERA_DEP_RE.match(raw_line):
                fail(f'Colnera would read {where} as a dependency line; use exactly '
                     f'"  - **Needs:** T###." or "  - **Builds on:** NNN/T###."')

            if raw_line.startswith('- ['):
                fail(f'Malformed checklist item at {where}: {raw_line}')

    if not folder_of:
        fail('No tasks found across specs/*/tasks.md')

    graph: dict[str, list[str]] = {}
    for task_id, number in folder_of.items():
        graph[task_id] = []
        for dep in needs[task_id]:
            if dep not in folder_of:
                fail(f'Unknown dependency {dep} for {task_id} at {location[task_id]}')
            if folder_of[dep] != number:
                fail(f'{task_id} needs {dep} from folder {folder_of[dep]}; write it as {folder_of[dep]}/{dep} '
                     f'under **Builds on:** (Colnera links dependencies only inside a folder)')
            graph[task_id].append(dep)
        for dep_folder, dep in builds_on[task_id]:
            if dep not in folder_of or folder_of[dep] != dep_folder:
                fail(f'{task_id} builds on {dep_folder}/{dep}, which is not in folder {dep_folder}')
            if dep_folder >= number:
                fail(f'{task_id} (folder {number}) builds on {dep_folder}/{dep}: a task may only build on '
                     f'earlier folders, and same-folder tasks belong under **Needs:**')
            graph[task_id].append(dep)

    for task_id, refs in spec_refs.items():
        if len(refs) != 1:
            fail(
                f'{task_id} must reference exactly one backlog id in parentheses, found {len(refs)}: {refs}'
            )

    visiting: set[str] = set()
    done: set[str] = set()

    def visit(key: str) -> None:
        if key in visiting:
            fail(f'Cycle detected at {key}')
        if key in done:
            return
        visiting.add(key)
        for dep in graph[key]:
            visit(dep)
        visiting.remove(key)
        done.add(key)

    for tid in graph:
        visit(tid)

    backlog = load_backlog()
    backlog_ids = set(backlog)
    backlog_of = {task_id: refs[0] for task_id, refs in spec_refs.items()}
    spec_backlog_ids = set(backlog_of.values())
    duplicated_refs = sorted(
        backlog_id for backlog_id in spec_backlog_ids
        if list(backlog_of.values()).count(backlog_id) > 1
    )
    if duplicated_refs:
        fail(f'Backlog task referenced by more than one spec task: {duplicated_refs}')

    missing_from_specs = sorted(backlog_ids - spec_backlog_ids)
    missing_from_backlog = sorted(spec_backlog_ids - backlog_ids)
    if missing_from_specs or missing_from_backlog:
        details = []
        if missing_from_specs:
            details.append(
                'missing from specs/ (add the task to specs/*/tasks.md or remove it from backlog/tasks.json): '
                + ', '.join(missing_from_specs)
            )
        if missing_from_backlog:
            details.append(
                'missing from backlog/tasks.json (add the task to the ledger and its dependencies export): '
                + ', '.join(missing_from_backlog)
            )
        fail('Backlog and Spec Kit export disagree. ' + ' | '.join(details))

    for task_id, backlog_id in backlog_of.items():
        entry = backlog[backlog_id]
        expected = sorted(entry.get('depends_on', []))
        actual = sorted(backlog_of[dep] for dep in graph[task_id])
        if expected != actual:
            fail(f'{task_id} ({backlog_id}) dependencies differ from backlog/tasks.json: '
                 f'specs have {actual}, the ledger has {expected}')
        if entry.get('milestone') != milestone_of[folder_of[task_id]]:
            fail(f'{task_id} ({backlog_id}) is in folder {folder_of[task_id]} '
                 f'(milestone {milestone_of[folder_of[task_id]]}) but the ledger says {entry.get("milestone")}')

    print(
        f'Validated {len(graph)} Spec Kit tasks ({unticked} open, {ticked} completed) '
        f'across {len(milestones)} milestones; dependency graph is acyclic and only points to the same or '
        f'earlier milestones; backlog and specs agree on {len(backlog_ids)} task ids, their dependencies '
        f'and milestones.'
    )

    if '--check' in sys.argv[1:]:
        check_export()


if __name__ == '__main__':
    main()

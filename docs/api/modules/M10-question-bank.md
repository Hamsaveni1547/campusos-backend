# M10 Question bank & secure papers — API notes for the frontend

All routes are under `/api/v1` with a bearer token and `X-Institution`. `GET qbank/options` → `types[]` (mcq, short, long, numerical), `difficulties[]`, `bloom_levels[]`, `paper_statuses[]` (draft, submitted, approved, sealed), `release_minutes_before`.

## Security

- Question bodies (text, options, answer) are encrypted at rest with AES-256-GCM (Laravel encrypter, no extra library). The master key is `CAMPUSOS_QBANK_KEY` (base64, 32 bytes) or, when empty, derived from `APP_KEY`. Changing it makes existing content unreadable.
- Sealing a paper encrypts its full content with a new random data key; the data key is wrapped with the master key and a SHA-256 digest detects tampering (`CONTENT_TAMPERED`).
- Every view, seal, release and refused release is logged with user and IP.

## Who can do what

| Role | Permissions |
|---|---|
| Institution admin, Examiner | `qbank.*` |
| Head of department | contribute and manage questions, set and review papers |
| Faculty | contribute questions (edit own), set papers |
| Institution head | access logs |

## Questions

- `GET courses/{course}/questions?filter[type]=&filter[unit]=&filter[difficulty]=&filter[status]=` (default active) → `{id, unit, type, marks, co_code, bloom_level, difficulty, status, text, options, answer, can_edit}`.
- `POST courses/{course}/questions`, `PATCH questions/{id}` `{unit?, type, marks, co_code?, bloom_level?, difficulty, text, options?[], answer?}` — `DUPLICATE_QUESTION` (same text, ignoring case and spacing), `OPTIONS_REQUIRED` (MCQ needs 2+), `QUESTION_IN_USE` (text or marks of a question in a sealed paper).
- `POST questions/{id}/retire` `{retired}`; `GET courses/{course}/question-coverage` → counts `by_unit`, `by_type`, `by_bloom`.

## Blueprints and generation

- `GET|POST courses/{course}/paper-blueprints`, `PATCH|DELETE paper-blueprints/{id}` `{name, duration_minutes, avoid_recent_papers, sections[] {name, type, marks, count, attempt?, units?[], bloom_levels?[], difficulty?}}` → adds `total_marks` (attempted × marks).
- `GET courses/{course}/upcoming-exams` → exams of unpublished cycles `{id, cycle, date, starts_at}` to link papers to.
- `POST paper-blueprints/{id}/generate` `{sets 1–4, exam_schedule_id?}` → sets A, B…; questions from the last N approved/sealed papers and other sets are used only when nothing else fits. `NOT_ENOUGH_QUESTIONS` (`context.section`).

## Papers

`draft → submitted → approved → sealed`

- `GET question-papers?filter[course]=&filter[status]=`, `GET question-papers/{id}` (metadata, `exam`, `release_window`, `can {view, submit, review, seal, delete, logs}`), `DELETE` (drafts).
- `POST question-papers/{id}/submit`, `…/review` `{approve, remarks?}` (not the setter: `SAME_PERSON`; returning needs remarks), `…/seal`.
- `GET question-papers/{id}/content` — before sealing: setters/reviewers, with answers. Sealed: `qbank.papers.release` only, from `release_minutes_before` minutes before the linked exam until it ends, without answers (`OUTSIDE_RELEASE_WINDOW`).
- `GET question-papers/{id}/access-logs` → `{action, user, ip, at}`.

## Paper-setting workflow (item 9)

HOD / exam cell (`qbank.requests.manage`) asks selected faculty (setters) to submit questions for one course's blueprint. Setter questions have status `submission` and stay out of the open bank until the final paper is chosen.

| Method | Path | Who | Notes |
|---|---|---|---|
| GET | `paper-requests` | signed in | `requests[]` I manage, `invitations[]` where I am a setter (`my_status` invited\|in_progress\|submitted) |
| POST | `paper-requests` | `qbank.requests.manage` | `course_id`, `blueprint_id`, `title`, `deadline`, `instructions?`, `min_submissions`, `setter_ids[]` (employees), `margin?` 1–3 (questions per place, default 1), and the exam: `exam_schedule_id` (timetabled exam of this course) **or** `exam_title`, `exam_date`, `starts_at`, `ends_at` (H:i) for an IA test. Errors: `EXAM_REQUIRED`, `SCHEDULE_MISMATCH`, `PATTERN_INVALID`, `TOO_FEW_SETTERS` (422). Setters are notified |
| GET | `paper-requests/{id}` | manager | Board: `setters[]` (status, questions, `coverage`), `pool` coverage, `papers[]` with `stats` (marks by unit and CO, Bloom, difficulty, average weightage, setters used) |
| POST | `paper-requests/{id}/remind` | manager | Notifies setters who have not submitted; returns `reminded` (count). Throttled 5/min |
| GET | `paper-requests/{id}/pool` | manager | Pooled questions with answers and setter, for picking by hand |
| POST | `paper-requests/{id}/build` | manager | `mode` generate (`count`, `source?` pool\|bank: filled place by place from the pattern) \| variants (`base_paper_id`, `count`: equivalent samples, see below) \| manual (legacy: `sections[][]` question ids). The pool needs `min_submissions` setters submitted. `NOT_ENOUGH_QUESTIONS` gives `context.slot` / `context.slots` |
| GET | `paper-requests/{id}/composer` | manager | `?paper=` (a draft of this request) or `?source=pool\|bank`. Returns `pattern`, `source`, `paper {id, set_code, origin, status, stats, empty[]}` or null, `places[]` (`key` e.g. "3.b", `section`, `slot`, `part`, `marks`, `group`, `constraints`, `question` id or null, `locked`), `questions[]` (with `setter` and `fits[]` place keys) |
| POST | `paper-requests/{id}/compose` | manager | `paper_id?` (else a new draft, 201), `source?`, `placements?` {place key: question id \| null}, `locked?[]` (omit to keep the current locks), `fill?` (auto-fill empty places). Returns the composer plus `short[]` (places auto-fill could not fill). Errors: `SLOT_UNKNOWN`, `QUESTION_MISMATCH`, `DUPLICATE_PICK` (422), `INVALID_STATUS` (409) |
| GET | `paper-requests/{id}/papers/{paper}` | manager | Candidate content with answers |
| POST | `paper-requests/{id}/finalise` | manager | `paper_id`: other candidates removed, its questions join the bank, the paper goes to review (then seal and timed release as before). A composed paper with empty places: `PAPER_INCOMPLETE` (422, `context.slots`) |
| GET | `paper-requests/{id}/mine` | the setter | Blueprint (with `pattern`), my questions, `coverage` (sections needed vs available, units, COs, marks, `ready`), `demand` (see below) |
| POST / PATCH / DELETE | `paper-requests/{id}/mine/questions[/{q}]` | the setter | `unit`, `type`, `marks`, `co_code?`, `bloom_level?`, `difficulty`, `weightage?` 1–5, `text`, `options?`, `answer?` |
| POST | `paper-requests/{id}/mine/submit` | the setter | Locks my questions |
| GET | `question-papers/{id}/pdf` | as for viewing the paper | Printable paper with a verification code; sealed papers only in the release window; logged `printed` |
| GET | `question-papers/{id}/answer-key.pdf` | setters/reviewers/managers before sealing; release holders from the window on | Scheme of evaluation; logged `answer_key` |

Every request summary carries `exam {title, date, starts_at, ends_at, scheduled}`; papers built from the request copy the exam, so the timed release works for IA tests too. The board adds `margin`, `blueprint.pattern`, `demand` and per-setter `demand {needed, have, complete}`.

`demand` = `{rows[], needed, have, complete}`. One row per kind of place in the pattern (same marks and constraints): `marks`, `type`, `units[]`, `cos[]`, `bloom[]`, `difficulty`, `places`, `needed` (= ceil(places × margin)), `have`. Each question counts once, towards the most specific row it fits. A setter submitting notifies the person who created the request (`qbank.paper_setting_update`).

**Composing.** Places are filled in paper order. Each takes an unused question that fits its marks and constraints, preferring (1) the unit and CO of a target (for samples, the same place in the base paper; for the second slot of an either/or pair, the partner already placed, so both choices test the same thing), then (2) the units used least so far, then (3) higher setter weightage. Locked places are kept by auto-fill and by samples; samples use none of the base paper's unlocked questions.

**Hand-offs** (notification `qbank.paper_setting_update`, in-app and email): a setter submits → the request creator; final paper chosen → reviewers (`qbank.papers.review` for all departments or the course department, not the person choosing); approved → the request creator and sealers (`qbank.papers.seal`); returned → the request creator with the remarks and a link to the composer, and the request reopens (`status` open, the paper back to draft); sealed → the request creator, with the time it opens for printing.

A paper (`GET question-papers/{id}`) also returns `exam` for IA tests entered on the request (`id` null, `cycle` = test name), `request {id, title, status}` when built from a paper-setting request, and `can.compose` (a returned draft the user can change in the composer).

**Printed layout.** `GET question-papers/{id}/content` and the candidate preview (`paper-requests/{id}/papers/{paper}`) return `layout`; `GET question-papers/{id}/answer-key` returns the answer-key `layout` (same access rules as the answer-key PDF, logged). `layout` = `header {institution, affiliation, logo, exam, date, starts_at, ends_at, duration_minutes, course_code, course_title, department, set_code, max_marks}`, `answers`, `instructions[]`, `columns {marks, level, co}`, `sections[] {title, rule, note, marks, rows[] {number, part, or_before, text, options, answer, marks, level (L1–L6), co}}`. The PDFs use the same layout: USN boxes, set code, Q.No | Question | M | L | C, OR rows, "Page x of y" and the verification code. Setter names, weightage, difficulty and internal ids never appear.

## Question form helpers

| Method | Path | Who | Notes |
|---|---|---|---|
| GET | `courses/{course}/question-form` | question bank users of that course | `units[]{number, title, topics[]}`, `outcomes[]{code, description, bloom_level}` for dropdowns |
| GET | `questions/{id}` | question bank users of that course | One question with `course` and `can_edit` (setters' unsubmitted questions are not shown) |

Saving a question checks that `unit` is one of the course's syllabus units and `co_code` one of its outcomes (when the course has them): `UNIT_INVALID` / `OUTCOME_INVALID` (422). The paper-setter view (`paper-requests/{id}/mine`) also returns `units` and `outcomes`.

## Paper patterns (v2)

A pattern is a tree stored on `paper_blueprints.structure`: sections → numbered questions (any marks) → parts a/b/c, with choice rules. Old flat blueprints open converted; every saved pattern also writes the flat `sections`, so existing papers and generation keep working.

```
{exam_kind: ia_test|assignment_test|semester_end|supplementary, max_marks, columns: [marks, bloom, co], notes: [],
 section_rule: {type: all} | {type: any, count},            // "answer any K sections completely"
 sections: [{title, note?, rule: {type: all} | {type: any, count} | {type: either_or},
   slots: [{marks, group?, optional?, constraints: {units[], cos[], bloom[], difficulty, type},
     parts: [{marks, constraints}]}]}]}
```

Questions are numbered across the paper and parts lettered automatically. Checks: answerable marks (after choices) = max marks; parts add up; either/or partners exist and carry equal marks; "any N" questions carry equal marks; sections of a section choice carry equal marks. Instructions are written from the rules (e.g. "Answer any FIVE full questions, choosing ONE full question from each module.") plus `notes`.

| Method | Path | Who | Notes |
|---|---|---|---|
| GET | `qbank/pattern-templates` | `qbank.papers.set` or `qbank.requests.manage` | `vtu_see_100`, `ia_50`, `autonomous_see_100`, `two_section_choice_30`, each with `summary` |
| POST | `paper-patterns/check` | same | `structure` → normalised `structure`, `issues[]{path, message}`, `answerable_marks`, `section_marks[]`, `printed_marks`, `questions`, `places`, `instructions[]` (nothing saved) |
| POST | `courses/{course}/paper-patterns` | same, own courses | `name`, `duration_minutes?`, `avoid_recent_papers?`, `structure` or `template`. Invalid → 422 `PATTERN_INVALID` with `context.issues` |
| GET / PUT | `paper-patterns/{id}` | view: question bank users; edit: as above | PUT refused (409 `PATTERN_IN_USE`) once approved or sealed papers use it |

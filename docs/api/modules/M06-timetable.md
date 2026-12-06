# M06 Timetable — API notes for the frontend

All routes are under `/api/v1` with a bearer token and `X-Institution`. Days are ISO numbers: 1 = Monday … 7 = Sunday.

## Who can do what

| Role | Permissions |
|---|---|
| Institution admin | `timetable.*` |
| Head of department | view, manage (periods, build), publish, adjust |
| Admin staff | view, manage, adjust |
| Institution head, Faculty | view |
| Student, teacher | `me/timetable` |

## Periods (bell schedule)

- `GET slot-templates` (anyone signed in) · `POST slot-templates` `{name, working_days[], is_default, slots[]: {label, starts_at "HH:MM", ends_at, is_break}}` — periods must be in order without overlap.
- `PATCH slot-templates/{id}` (slots can be replaced only while no timetable uses the template) · `DELETE` when unused.

## Building a section timetable

- `GET timetables` (filters `term` default current, `status`, `programme`) · `POST timetables` `{term_id, section_id, slot_template_id}` (one per section per term).
- `GET timetables/{id}` → `slots`, `working_days`, `entries[]` (`day_of_week, slot_id, class_id, course, component, teacher, room`), `classes[]` (courses of the section with allocated teachers), `planned_hours[]` (periods per week vs allocated hours), `clashes[]`.
- `POST timetables/{id}/entries` `{day_of_week, time_slot_id, offering_section_id, employee_id?, room_id?, component?}` — teacher defaults to the class's allocated teacher. `PATCH|DELETE timetable-entries/{id}`. Draft only.
  Refused with `SECTION_BUSY`, `TEACHER_BUSY`, `ROOM_BUSY` (overlapping time on the same day in the same term), `SLOT_INVALID` (break / other template), `DAY_INVALID`, `CLASS_INVALID`, `TEACHER_NOT_ALLOCATED`.
- `POST timetables/{id}/publish` (refused with `CLASHES` + `context.clashes`, or `TIMETABLE_EMPTY`) · `POST timetables/{id}/unpublish` (back to draft; republishing raises `version`) · `DELETE` drafts.

## Views (published only)

- `GET timetable-view/week?filter[section|teacher|room]=id&filter[term]=` → `entries[]` with `slot, starts_at, ends_at`.
- `GET timetable-view/day?filter[...]=id&date=` → `periods[]` for the date with `status`: `scheduled`, `cancelled`, `substituted`, `extra`, `handed_over` (teacher view when a substitute took the period), `reason`.
- `GET me/timetable?date=` → `as` (student | teacher), `today[]`, `week`.

## Day-to-day changes (`timetable.adjust`)

- `GET timetable-adjustments?filter[from]&filter[to]` (default this week).
- `POST timetable-adjustments` `{entry_id, date, type: cancelled|substituted, substitute_employee_id?, reason?}` — date must fall on that weekday within the term; substitute must be free then (`TEACHER_BUSY`); one change per period per date (`ALREADY_ADJUSTED`).
- `POST timetable-adjustments/extra` `{timetable_id, date, time_slot_id, offering_section_id, employee_id?, room_id?, reason?}` — the section must be free then.
- `DELETE timetable-adjustments/{id}` restores the regular period.

## Later

iCal export. (Automatic generation, teacher availability, lab batches and utilisation reports are done; see below.)

## Generator (E4)

Not AI: a constraint algorithm. Hard rules: no teacher, room or section double booking across every timetable of the term; teacher availability; room type (theory → classroom, lab → laboratory) and size; labs as 2 consecutive periods without a break; a teacher's daily limit. Soft rules: one theory period of a course per day, balanced daily load, labs after 12:00, department rooms first. Published timetables are skipped; locked periods are kept.

| Method | Path | Who | Notes |
|---|---|---|---|
| POST | `timetable-generations` | `timetable.manage` (HOD: own department) | `term_id`, `department_id?`, `slot_template_id?` (default), `overwrite` (default true), `max_per_day` (2–8, default 5), `seed?` → `report{placed, required, quality %, duration_ms, sections[]{section, timetable_id, placed, required, unplaced[]{course, component, teacher, periods, reason}}, skipped[]}` |
| GET | `timetable-generations`, `timetable-generations/{id}` | `timetable.manage` | Last 20 runs / one run |
| POST | `timetable-entries/{id}/lock` | `timetable.manage` | `locked` true\|false |
| GET / PUT | `employees/{id}/availability` | the teacher or `timetable.manage` | Grid on the default template; PUT `cells[]{day, slot_id}` = unavailable periods |
| GET | `timetable-reports/utilisation?term_id=&type=teacher\|room&department_id=` | `timetable.view` | `capacity` (periods a week), `rows[]{name, used, percent}` |

## Faculty allocation and semester-wise generation

Order of work: **Academic year → Term → Course (programme) → Semester → allocate faculty → readiness → generate (drafts) → review and edit → publish.** The semester running in a term comes from the students' term registrations for that term (`term_registrations.term_number`), not from the semester number alone. HODs only see and change their own department (`OUTSIDE_DEPARTMENT` 403).

### Allocation rules (`academics.allocations.manage`)

- One teacher per section and subject for theory and tutorial (`ONE_TEACHER_PER_CLASS` 409); the same teacher may add a tutorial. Other sections of the subject may have other teachers.
- Labs: one teacher per lab batch. When the section has lab batches, `lab_batch_id` is required (`LAB_BATCH_REQUIRED` 422); a batch of another section or term is `LAB_BATCH_INVALID`; a batch (or a whole-section lab) that already has a teacher is `ALREADY_ALLOCATED` 409. One teacher may take several batches.
- Weekly and daily workload limits are checked (`WORKLOAD_LIMIT`); those who may override give `override_reason`.

| Method | Path | Notes |
|---|---|---|
| GET | `semester-allocations?term_id=&programme_id=&semester=` | `term{id, name, type, academic_year}`, `programme`, `semester`, `can_override`, `registered`, `without_section`, `sections[]{id, name, batch, students, without_lab_batch, lab_batches[]}`, `subjects[]{offering_id, code, title, type, scheduled, weekly_hours, classes[]{id, section, teachers[], lab_batches[]{id, name, teacher}}}`, `not_offered[]` |
| POST | `offering-sections/{id}/allocations` | `employee_id`, `component` theory\|lab\|tutorial, `weekly_hours`, `lab_batch_id?`, `override_reason?` |
| PUT | `faculty-allocations/{id}` | Replace the teacher: `employee_id`, `override_reason?`. Theory moves all the old teacher's non-lab hours of the class; draft timetable periods follow. Refused with `TIMETABLE_PUBLISHED` once the section's timetable is published. |
| DELETE | `faculty-allocations/{id}` | Remove a teacher |
| GET | `employees/{id}/workload?term_id=&add_hours=` | Current load, total after the change, limits, warnings — shown before confirming |

### Readiness (blocks generation)

`GET timetable-generations/readiness?term_id=&programme_id=&semester=&slot_template_id=` → `{ready, errors, warnings, checks[]{key, title, ok, items[]{level: error|warning, message}}}`.

| Check | Errors (block) | Warnings |
|---|---|---|
| `students` | No registrations for the semester in the term; registered students without a section | No lab batches (labs run with the whole section); students not in a lab batch; term type does not match the semester |
| `subjects` | No timetabled subjects; a subject without weekly hours | Curriculum subjects not offered; types that are not timetabled (project, internship…) |
| `faculty` | "Faculty allocation is missing for {subject} – Section {X}[ – Batch {B}]"; more than one teacher for a section and subject | Teachers over their weekly limit |
| `configuration` | No periods; no classroom; fewer laboratories than lab batches; more periods needed than the week has | Sections already published (skipped) |

`POST timetable-generations` with `programme_id` and `semester` runs the same check first and refuses with `NOT_READY` 422 (`context.readiness`). When ready it generates every section and lab batch of the semester as drafts; each batch's lab uses its own teacher. Publishing still refuses timetables with clashes.

### Screens

- **Academic setup → Faculty allocation** (`/faculty-allocation`): selectors, a card per subject with a row per section or lab batch, Allocate / Replace / Remove with the workload preview.
- **Generate timetable**: Academic year, Term, Course and Semester selectors, the readiness card with links to fix each item; Generate is disabled until ready.

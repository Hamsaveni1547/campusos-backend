# M18 Mentoring

Permissions: `mentoring.allocate`, `mentoring.mentor`, `mentoring.notes.confidential`, `mentoring.reports.view`.

| Method | Path | Who | Notes |
|---|---|---|---|
| GET | `mentoring/assignments?filter[section]=` | allocate / reports | Students of a section with current mentor |
| POST | `mentoring/allocate` | allocate | `section_ids[]`, `mentor_ids[]`; shares unassigned students round-robin by roll number |
| POST | `students/{student}/mentor` | allocate | `mentor_id`, `reason`; closes the current assignment (history kept) |
| GET | `mentoring/at-risk?filter[section]=` | reports | Students with flags and reasons |
| GET | `me/mentees` | mentor | Own mentees with flags |
| GET | `mentees/{student}` | mentor of student, reports | Profile, guardians, attendance, result, fees, notes, concerns, meetings |
| POST | `mentees/{student}/notes` | mentor | `body`, `visibility` shared\|confidential |
| POST | `mentees/{student}/concerns` | mentor | `category`, `description`, `action_plan`, `review_on` |
| PATCH | `student-concerns/{concern}` | mentor | `action_plan`, `review_on`, `resolve`, `outcome` |
| GET/POST | `mentoring-meetings` | mentor | Group meeting: `student_ids[]`, `scheduled_at`, `agenda` |
| PATCH | `mentoring-meetings/{meeting}` | mentor | `status` scheduled\|held\|cancelled, `scheduled_at`, `minutes`, `attended_ids[]` |
| GET | `me/mentor` | student | Mentor and meetings (minutes hidden) |
| POST | `me/mentor/meeting-requests` | student | `agenda` |

Confidential notes are seen only by their author and holders of `mentoring.notes.confidential`. Note text is not written to the audit log.

Errors: `NO_MENTORS`, `MENTOR_INVALID`, `NO_CHANGE`, `NOT_MENTEE`.

## At-risk score (item 7)

Each active student gets a score of 0–100, recomputed nightly (`mentoring:score-risk`, 02:30) and on demand. Points come from fixed rules and are shown as reasons:

| Factor | Points |
|---|---|
| Attendance this semester | < 85%: 6 · < 75%: 18 · < 65%: 30 |
| Internal marks this semester | < 60%: 8 · < 50%: 20 · < 40%: 30 |
| Backlogs | 10 each, at most 25 |
| CGPA | < 6: 5 · < 5: 10 |
| Fees overdue | 5 |
| Open concerns | 5 each, at most 10 |

Levels: `high` ≥ 50, `medium` ≥ 25, `low` > 0, `none`. `risk` = `{score, level, trend (change since last run), reasons[], factors{}, computed_at}`.

| Method | Path | Who | Notes |
|---|---|---|---|
| GET | `mentoring/at-risk` | `mentoring.reports.view` | Now sorted by score; each row has `risk`. `filter[level]` high\|medium\|low (default all three), `filter[section]`. Scores the scope on first use |
| POST | `mentoring/at-risk/refresh` | `mentoring.reports.view` | Recompute now for my scope → `scored` |
| GET | `mentoring/at-risk/insights?language=en\|kn` | `mentoring.reports.view` | `counts`, `reasons` (kind → students), `sections[]`, AI `summary` and `actions[]` (cached 6 h) |
| POST | `mentees/{id}/action-plan` | mentor / counsellor / reports viewer | AI 4-week plan: `summary`, `goals[]`, `weekly[]`, `talking_points[]`, `involve`, plus `risk`. Uses risk reasons, weak course outcomes and open concern types; no names or notes are sent |

`me/mentees` and `mentees/{id}` now include `risk`. AI feature switch: `mentoring` in settings group `ai`.

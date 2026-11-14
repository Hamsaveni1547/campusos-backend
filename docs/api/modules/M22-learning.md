# M22 Learning pathway

Course-outcome (CO) strengths from internal assessments, AI study plans, practice quizzes and career-track fit.
Scores need no AI; plans, quizzes and career advice use AI (settings group `ai`, feature `learning`). Student names are never sent to AI.
Levels: `strong` ≥ 70%, `on_track` ≥ 50%, `needs_work` below 50%, `not_assessed`.

| Method | Path | Who | Notes |
|---|---|---|---|
| GET | `me/learning` | `learning.pathway.use` (students) | `term`, `courses[]` (overall, attendance, `outcomes[]` with score, class_average, level; units; textbooks), `weak_outcomes[]`, `past` (cgpa, backlogs), `goal`, `tracks[]` (fit 0–100, level, related courses), `quizzes[]`, `ai` |
| PUT | `me/learning/goal` | student | `track`: software_developer \| data_analyst \| ml_engineer \| cloud_devops \| business_analyst |
| POST | `me/learning/plan` | student | `course_id`, `language` en\|kn → `summary`, `weeks[]{title, tasks[]}`, `tip` (cached a day) |
| POST | `me/learning/career-advice` | student | `track?`, `language?` → `summary`, `strengths[]`, `learn_next[]{skill, why, resource}`, `project` |
| POST | `me/learning/quizzes` | student | `course_id`, `co_code` → 5 AI questions without answers (201) |
| POST | `me/learning/quizzes/{id}/submit` | the student | `answers[]` (option index or null) → `score`, each question's `answer`, `chosen`, `correct`, `hint` |
| GET | `students/{id}/learning` | `learning.insights.view` (department, or the student's mentor) | Same as `me/learning` plus `student` |
| GET | `classes/{id}/learning` | `learning.insights.view` (class teacher or department) | `outcomes[]` (average, below_target), `needs_help[]` (weak COs, lowest first) |

Practice quizzes never use question-bank questions: those stay confidential for exam papers.
The assistant has a `my_learning` tool.

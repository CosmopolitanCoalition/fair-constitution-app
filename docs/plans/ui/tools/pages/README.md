# Pages kept with the rubric

Each folder holds one page, the program that writes it, and the data it reads. A signed-in person opens a page on a node at `/workspace/rubric/<folder>`. The rubric page links to each one.

| Folder | Page | Write it again |
|---|---|---|
| `setup_flow` | Fresh node setup flow: the design of 2026-12-14. Stages, steps, questions, build list, outside connections. | `python docs/plans/ui/tools/pages/setup_flow/gen_page.py` |
| `walk_list` | Defiant walk list of 2026-12-14: the rows that need the operator, and the rows the desk checked. | `python docs/plans/ui/tools/pages/walk_list/gen_walk.py docs/plans/ui/tools/pages/walk_list extra` |
| `grand_plan` | Grand plan: the fleets and their rows, read from `work.json`. | `python docs/plans/ui/tools/pages/grand_plan/gen_grand_plan.py docs/plans/ui/tools/pages/grand_plan/index.html` (run from the repository root) |

A page here is a record of its date. The list of work is `work.json` and the open questions are in `gen_app_rubric.py`.

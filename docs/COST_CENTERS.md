# Cost centers

Three things, kept apart:

| | What | Example |
|---|---|---|
| **Cost center** | Flat list, **unique code**. One row per real cost center. | `Detailmen & Salesmen`, `Accting,Clerical,Sec`, `Engineering - Admin` |
| **Group** (tree node) | The tree, up to 2 levels. Names only. | `1-Field Force` > `PHARMA - CAT1` |
| **Placement** | A cost center put under a group. The same cost center can be placed under many groups. | `1-Field Force > PHARMA - CAT1 > Detailmen & Salesmen` |

An employee is assigned to **one placement**: the full path (group path + cost center). A full path has at most 3 levels
(`max_level` in config/costcenters.php), so groups have at most 2 levels and the cost center is the last. A cost center can sit directly under a
level-1 group (`Engineering > Engineering - Admin`), and a group can have both cost centers and sub-groups.

## Totals
* **Per path** (placement): `1-Field Force > PHARMA - CAT1 > Detailmen & Salesmen`.
* **Per cost center**, wherever it is placed: all of `Detailmen & Salesmen` (employees total on Payroll > Cost centers).
* **Per group**: "on it" (cost centers placed directly under it) and "incl. below" (it and every sub-group). Nobody is counted twice: an employee sits on one placement.

## Upgrade from the single-tree version
1. Copy over the project. Changed or new files:
   `config/costcenters.php`, `config/navigation.php`, `config/permissions.php` (wording only),
   `database/migrations/2028_05_01_000000_restructure_cost_centers.php`,
   `app/Models/CostCenter.php` (now the flat list), new `CostCenterNode.php`, `CostCenterPlacement.php`, `EmployeeCostCenter.php`,
   `app/Payroll/CostCenterTree.php`, `app/Services/CostCenterService.php`,
   `app/Http/Controllers/CostCenterController.php`, new `CostCenterTreeController.php`, `CostCenterAssignmentController.php`,
   `routes/cost_centers.php`, `resources/views/payroll/cost-centers/{index,tree,assign}.blade.php`,
   `resources/views/employees/tabs/_cost_center.blade.php`, `tests/Unit/Payroll/CostCenterTreeTest.php`.
   No other manual edits: routes, permissions and the employee tab were wired by the first version. If you did not copy `config/navigation.php`,
   make the Payroll > Cost centers menu: `Cost centers` (/payroll/cost-centers), `Cost center tree` (/payroll/cost-centers/tree), `Assign to employees`.
2. `php artisan migrate`
3. `php artisan optimize:clear` and `php artisan route:clear`
4. Tests: `php artisan test tests/Unit/Payroll/CostCenterTreeTest.php`

**The migration refuses to run if any employee already has a cost center** (the old ids mean something else). It then rebuilds the tables and converts
any rows of the old tree: rows with sub-levels become groups; lowest-level rows become cost centers keeping their code, placed under their parent;
rows with the same name (for example `Office` under Packing and under Production) become ONE cost center placed twice (the first code is kept).
`migrate:rollback` returns the old empty structure (data is not converted back).

## Setting up (order)
1. **Payroll > Cost centers**: add every cost center with a unique code.
2. **Payroll > Cost center tree**: add groups (`1-Field Force`, then `PHARMA - CAT1` under it), then "Place cost center" on each group.
3. **Payroll > Cost centers > Assign to employees** (or the employee's Cost center tab): pick the full path.

## Rules
* **Cost center**: code is unique and cannot change; names are unique (case-insensitive). Never deleted, only deactivated. Deactivating is refused while it
  is still placed in the tree (remove its placements first).
* **Group**: names are unique among siblings. Never deleted, only deactivated; refused while it has active sub-groups or placed cost centers.
  Adding a group under a level-2 group is refused (no room left for the cost center).
* **Placement**: a cost center sits once under a group; removing one only removes that path (the cost center stays elsewhere) and is refused while
  employees are on it. A removed placement can be restored. Changing the tree needs cost-centers.manage plus schemes.all (the tree is global).
* **Assigning**: one placement per employee, active (the placement, its cost center and every group above it), employee active. Each change is a new
  immutable row with effective date, reason, who, and a snapshot of the full path. Several can share a date: the last saved is in force. An employee already
  on that path on that date is left alone (counted as unchanged). The row also stores `cost_center_id` and `node_id` (copied from the placement) for reports.
* **Bulk screen** (Assign to employees): filters (name, scheme, department, MiHCM cost center, no cost center yet, payroll), tick employees or
  "apply to all matching the filters" (up to 5000), pick the full path, date and reason. All or nothing.
* **Employee page > Cost center tab**: today's path, the MiHCM value for reference, full history, and a form to change it.
* **MiHCM value** is stored in employees.mihcm_costcenter, read-only; the sync never touches assignments.
* Users see and assign only employees of their schemes (out-of-scope is not found). Employee counts are limited the same way.
* Audit: cost center, group and placement changes (model audit), single assignments (one entry per employee), bulk (one summary entry, up to 200 employee ids).

## For the pay run (not built yet)
Use the PERIOD END date, like the salary lookup.
1. **Block**: call CostCenterService::assertAllAssigned($employeeIds, $period->period_end) when the run is created and again before approval.
   It throws a ValidationException naming the employees without a cost center. CostCenterService::missing() gives the list for a screen.
2. **Snapshot**: the same call returns employee id => snapshot, and CostCenterService::snapshots() gives it without blocking. Store on each employee line:
   `placement_id`, `cost_center_id`, `cost_center_code`, `cost_center_name`, `path`, and per GROUP level the id and name (`cc1_node_id`, `cc1_name`,
   `cc2_node_id`, `cc2_name`; level 2 is NULL when the cost center sits directly under a level-1 group). Later renames, moves or deactivations never change a finished run.
3. **Reports per run** (from the stored columns, never join to the live tables):
   * total for a cost center wherever it sits: group by `cost_center_code` (all of `Detailmen & Salesmen`),
   * total for one path: group by `placement_id` (or `path`) (`1-Field Force > PHARMA - CAT1 > Detailmen & Salesmen`),
   * roll-up by group: group by `cc1_name`, then `cc2_name` (NULL shown as "-"); totals roll up without double counting.

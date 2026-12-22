<?php

/*
 | Permission catalogue: group => [permission-name => label].
 | Add new permissions here, then run: php artisan db:seed --class=AccessControlSeeder
 */
return [
    'Users' => [
        'users.view'           => 'View users',
        'users.create'         => 'Create users',
        'users.edit'           => 'Edit users & assign roles',
        'users.toggle'         => 'Activate / deactivate users',
        'users.reset-password' => 'Reset user passwords',
    ],
    'Employees' => [
        'employees.view'     => 'View employees',
        'employees.status'   => 'Activate / deactivate employees',
        'employees.fund'     => 'Set provident fund type (EPF / MSPS)',
        'employees.tin'      => 'View and edit the employee TIN number (Employment tab)',
        'employees.sync'     => 'Run MiHCM employee sync',
        'employees.sync-log' => 'View sync history',
    ],
    'Bank accounts' => [
        'bank-accounts.view'     => 'View employee bank accounts (masked)',
        'bank-accounts.reveal'   => 'Show full account numbers',
        'bank-accounts.add'      => 'Add employee bank accounts',
        'bank-accounts.activate' => 'Change the active bank account',
        'bank-accounts.remove'   => 'Remove employee bank accounts',
        'bank-accounts.import'   => 'Upload employee bank accounts from Excel (also needs "Add employee bank accounts")',
    ],
    'Banks & branches' => [
        'bank-master.view'   => 'View banks and branches',
        'bank-master.add'    => 'Add banks and branches',
        'bank-master.remove' => 'Remove banks and branches',
    ],
    'Company' => [
        'company.view'                    => 'View the company details and paying accounts (account numbers masked)',
        'company.manage'                  => 'Change the company details (also needs all-scheme access)',
        'company-bank-accounts.manage'    => 'Add, make default, activate, deactivate and remove paying accounts (also needs all-scheme access)',
        'company-bank-accounts.reveal'    => 'Show full paying account numbers',
    ],
    'Pay components' => [
        'pay-components.view'     => 'View pay components and use the test panel',
        'pay-components.manage'   => 'Create and change pay components (fixed, input and system types)',
        'pay-components.formulas' => 'Create and change formula and percentage components',
    ],
    'Pay component groups' => [
        'pay-component-groups.view'   => 'View pay component groups',
        'pay-component-groups.manage' => 'Create, change and deactivate pay component groups',
    ],
    'Pay periods' => [
        'pay-periods.view'     => 'View pay periods (of your schemes)',
        'pay-periods.generate' => 'Generate and refresh the pay periods of a scheme for a tax year',
        'pay-periods.close'    => 'Close a pay period',
        'pay-periods.reopen'   => 'Reopen a closed pay period',
        'pay-periods.open' => 'Open a pending pay period (also lets you open the next period when closing one)',
    ],
    'Pay inputs' => [
        'pay-inputs.view'   => 'View pay inputs and their history (of your schemes)',
        'pay-inputs.manage' => 'Enter, replace and remove pay inputs on screen (period must be open)',
        'pay-inputs.import' => 'Upload pay inputs from Excel, apply and reverse uploads (period must be open)',
    ],
    'Salary structures' => [
        'salary-structures.view'   => 'View salary structures (of your schemes)',
        'salary-structures.manage' => 'Create and change salary structures (of your schemes)',
    ],
    'Employee salary' => [
        'employee-salary.view'   => 'View employee salary tab (amounts masked)',
        'employee-salary.reveal' => 'Show salary amounts',
        'employee-salary.manage' => 'Assign structures, change salary components, rate basis, hours limit and statutory exemption',
    ],
    'Salary adjustments' => [
        'salary-adjustments.view'     => 'View salary adjustments (of your schemes; amounts masked, "Show amounts" needs the salary reveal permission)',
        'salary-adjustments.manage'   => 'Prepare salary adjustments on screen (increment amount, increment portion, new salary), apply and discard them',
        'salary-adjustments.import'   => 'Download the Excel sheet, upload salary adjustments, apply and discard those uploads',
        'salary-adjustments.rollback' => 'Roll back an applied salary adjustment',
    ],
    'Salary setup' => [
        'salary-setup.view'   => 'View bulk salary set-ups (of your schemes; amounts masked, "Show amounts" needs the salary reveal permission)',
        'salary-setup.manage' => 'Assign a structure to many employees on screen (employees with no salary yet), apply and discard those set-ups',
        'salary-setup.import' => 'Download the Excel sheet, upload initial salary structures and amounts, apply and discard those uploads',
    ],
    'Statutory' => [
        'statutory.view'           => 'View tax tables, contribution rates and employee rates',
        'statutory.manage'         => 'Add tax table versions and EPF / MSPS / ETF rate versions (also needs all-scheme access)',
        'statutory.employee-rates' => 'Set an employee\'s own EPF / MSPS contribution rate (of your schemes)',
    ],
    'Loans' => [
        'loans.view'            => 'View loans, loan types and monthly loan deductions (of your schemes)',
        'loans.manage'          => 'Create loans, change interest rates, cancel loans, record monthly deductions',
        'loans.settle'          => 'Settle loans early (cash received)',
        'loans.waive-interest'  => 'Ignore the interest when settling a loan early',
        'loans.import'          => 'Import existing loans from Excel and reverse imports',
        'loans.valuation'       => 'Run loan fair value (market rates and saved valuations also need all-scheme access)',
        'loan-types.manage'     => 'Create and change loan types',
    ],
    'Hire purchases' => [
        'hire-purchases.view'           => 'View hire purchases, vendors, the employee Hire purchases tab and monthly deductions (of your schemes)',
        'hire-purchases.manage'         => 'Create hire purchases, change future deductions, record monthly deductions',
        'hire-purchases.stop'           => 'Stop the deductions of a hire purchase (for example when the employee leaves)',
        'hire-purchase-vendors.manage'  => 'Add, change and deactivate hire purchase vendors',
    ],
    'Attendance & leave' => [
        'attendance.view'     => 'View attendance (timesheets, employee Attendance tab, payroll preview)',
        'leave.view'          => 'View leave requests (employee Leave tab)',
        'attendance.load'     => 'Load attendance and leave from MiHCM',
        'attendance.load-log' => 'View load history and data-quality reports',
        'leave-types.manage'  => 'Mark leave types as paid or no-pay',
    ],
    'Schemes' => [
        'schemes.all'          => 'Access ALL schemes (no employee restriction)',
        'schemes.view'         => 'View schemes (and their pay settings)',
        'schemes.edit'         => 'Edit schemes',
        'schemes.allocate'     => 'Allocate schemes to users',
        'schemes.pay-settings' => 'Edit scheme pay settings (cycles, windows, pay dates, statutory timing, default fund)',
    ],
    'Audit' => [
        'audit.view'   => 'View audit log',
        'audit.export' => 'Export audit log',
    ],
    'Roles' => [
        'roles.view'   => 'View roles',
        'roles.create' => 'Create roles',
        'roles.edit'   => 'Edit roles & permissions',
        'roles.toggle' => 'Activate / deactivate roles',
    ],
    'Cost centers' => [
        'cost-centers.view'   => 'View cost centers, the cost center tree and employee cost centers (of your schemes)',
        'cost-centers.manage' => 'Add, rename, activate and deactivate cost centers and groups, and place cost centers in the tree (also needs all-scheme access)',
        'cost-centers.assign' => 'Assign cost centers to employees (of your schemes)',
    ],
    'Expense claims' => [
        'expense-claims.view' => 'View expense claims of a pay period (of your schemes)',
        'expense-claims.pay'  => 'Mark expense claims as paid',
    ],
    'Pay runs' => [
        'pay-runs.view'   => 'View pay runs (of your schemes)',
        'pay-runs.create' => 'Create pay runs, add and remove employees, change the paying account',
        'pay-runs.manual' => 'Enter days, hours, manual variables and manual lines in a pay run',
        'pay-runs.cancel' => 'Cancel a pay run that is not approved',
        'pay-runs.hold'   => 'Hold and release an employee\'s payment (any time, also after lock)',
        'pay-runs.calculate' => 'Calculate and recalculate a pay run',
        'pay-runs.amounts'   => 'See calculated amounts (net pay, totals, pay lines) in a pay run',
        'pay-runs.export' => 'Export the pay run register to CSV (also needs the permission to see amounts)',
        'pay-runs.review'  => 'Review a calculated pay run',
        'pay-runs.approve' => 'Approve a reviewed pay run',
        'pay-runs.lock'    => 'Lock an approved pay run (records loan and hire purchase installments, locks the pay period)',
    ],
];

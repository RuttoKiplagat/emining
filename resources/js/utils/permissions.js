export const PERMISSIONS = {
    USERS: { VIEW: 'users.view', CREATE: 'users.create', UPDATE: 'users.update', DELETE: 'users.delete', MANAGE_ROLES: 'users.manage_roles' },
    STUDENTS: { VIEW_ALL: 'students.view_all', VIEW_OWN: 'students.view_own', VIEW_ASSIGNED: 'students.view_assigned', CREATE: 'students.create', UPDATE: 'students.update', UPDATE_OWN_PROFILE: 'students.update_own_profile' },
    DEPARTMENTS: { VIEW: 'departments.view', MANAGE: 'departments.manage' },
    PROGRAMS: { VIEW: 'programs.view', MANAGE: 'programs.manage' },
    UNITS: { VIEW: 'units.view', MANAGE: 'units.manage' },
    REGISTRATIONS: { VIEW_ALL: 'registrations.view_all', MANAGE: 'registrations.manage', REGISTER_OWN: 'registrations.register_own' },
    ATTENDANCE: { VIEW_ALL: 'attendance.view_all', VIEW_OWN: 'attendance.view_own', RECORD: 'attendance.record' },
    ASSESSMENTS: { VIEW_ALL: 'assessments.view_all', VIEW_OWN: 'assessments.view_own', MANAGE: 'assessments.manage' },
    EXAMINATIONS: { VIEW_ALL: 'examinations.view_all', MANAGE: 'examinations.manage', ENTER_MARKS: 'examinations.enter_marks', APPROVE_RESULTS: 'examinations.approve_results' },
    RESULTS: { VIEW_ALL: 'results.view_all', VIEW_OWN: 'results.view_own', PUBLISH: 'results.publish' },
    FINANCE: { VIEW_ALL: 'finance.view_all', VIEW_OWN: 'finance.view_own', MANAGE_STRUCTURES: 'finance.manage_structures', RECORD_PAYMENT: 'finance.record_payment', ISSUE_RECEIPT: 'finance.issue_receipt', EDIT_TRANSACTION: 'finance.edit_transaction', VIEW_REPORTS: 'finance.view_reports' },
    ADMISSIONS: { VIEW: 'admissions.view', MANAGE: 'admissions.manage', ADMIT: 'admissions.admit' },
    TIMETABLE: { VIEW: 'timetable.view', MANAGE: 'timetable.manage' },
    REPORTS: { ACADEMIC: 'reports.academic', FINANCIAL: 'reports.financial', ADMISSIONS: 'reports.admissions' },
    AUDIT: { VIEW: 'audit.view' },
    SETTINGS: { MANAGE: 'settings.manage', SYSTEM: 'settings.system' },
};

export const ROLES = {
    SUPER_ADMIN: 'super_admin',
    ADMIN: 'admin',
    REGISTRAR: 'registrar',
    ADMISSIONS_OFFICER: 'admissions_officer',
    FINANCE_OFFICER: 'finance_officer',
    TEACHER: 'teacher',
    STUDENT: 'student',
};

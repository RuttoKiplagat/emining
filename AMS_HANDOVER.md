# EMINING TRAINING INSTITUTE AMS — PROJECT HANDOVER & ROADMAP

**Document Version**: 2.0.0  
**Updated At**: 2026-10-12  
**Target Next Agent**: AI Pair Programmer (Gemini 3.1 Pro / Antigravity Agent)

---

## 1. PROJECT SPECIFICATION & ARCHITECTURE

### Repository Locations & Environments
* **Backend (Laravel 12 API)**: `C:\xampp\htdocs\emining`
  * Serving Port: `http://localhost:8000` (or `http://127.0.0.1:8000`)
  * Database: MySQL / MariaDB on `127.0.0.1:3306`, database name: `emining`
  * Authentication: Laravel Sanctum Bearer tokens (via `personal_access_tokens` table)
  * Authorization: Native Laravel Gates, Policies, and `CheckPermission` middleware (`alias: permission`)
* **Frontend (Vue 3 SPA)**: `C:\xampp\htdocs\eminingfrontend`
  * Dev Server: `http://localhost:5173`
  * Build Tool: Vite v7.3.6
  * State Management: Pinia 3 (`src/stores/*`)
  * HTTP Client: Axios (`src/api/axios.js` configured with Bearer token interceptor)
  * Routing: Vue Router 4 (`src/router/*`)
  * Styling: Tailwind CSS v4 (`@tailwindcss/vite`)

---

## 2. VERIFIED BASELINE STATUS (FACT-CHECKED)

Every claim in this section has been directly executed and verified on the local machine:

1. **Backend Test Suite**:
   * **Result**: **PASS** — **89 tests passed, 196 assertions** (`php artisan test`).
   * Tests cover RBAC, user management, academic structure (departments, programs, units, academic calendar), student/teacher security, unit registrations, attendance, exam periods, grading idempotency, finance/ledgers, admissions workflows, notifications, and reports.
2. **Frontend Compilation**:
   * **Result**: **PASS** — `npm run build` compiles **175 modules** with 0 errors in under 4 seconds.
3. **Browser Acceptance Test Suite**:
   * **Result**: **PASS** — **26 / 26 scenarios passed (100.0%)** via automated Puppeteer E2E acceptance suite (`node acceptance_phase2.cjs`).
   * Comprehensive end-to-end verification covering:
     * Super Admin login & session persistence.
     * Department creation, code/name search indexing, inline update, and deletion safeguards.
     * Program creation linked to department, level/duration settings, and search verification.
     * Unit creation with credit hours and Core/Elective classification under department.
     * Safeguard block preventing cascade deletion of departments with active programs/units.
     * Academic Calendar management with tab switching: Academic Years, Semesters, Intakes.
     * Clean cascading deletion order: Intakes -> Semesters -> Academic Years -> Units -> Programs -> Departments.
     * RBAC authorization enforcement: Student access blocked from `/departments` and `/academic-years` (HTTP 403), and mutation controls suppressed on `/programs` and `/units`.
4. **Database & Data**:
   * MySQL daemon runs via `C:\xampp\mysql\bin\mysqld.exe --standalone --console`.
   * All database migrations (Phases 1 through 12) are applied.
   * **DO NOT** run destructive commands (`migrate:fresh`, `db:wipe`, `migrate:reset`).
5. **Verified Credentials**:
   * **Super Admin**: `superadmin` / `password`
   * **Administrator**: `admin` / `password`
   * **Registrar**: `registrar` / `password`
   * **Finance Officer**: `finance` / `password`
   * **Admissions Officer**: `admissions` / `password`
   * **Teacher**: `STF/2026/001` / `password`
   * **Student**: `EMI/2026/001` / `password123` *(Note: student password is `password123`)*

---

## 3. COMPLETED PHASES & CHECKPOINTS

### Phase 1: Core System & Administrative Modules (Completed & Verified)
* **Users Management (`src/views/admin/Users.vue`)**: Searchable, paginated user table with add/edit modal, active status toggles, role assignments, and self-deletion safeguards.
* **Roles & Permissions (`src/views/admin/Roles.vue`)**: System roles protection, permission matrix grouped logically, create/edit role dialog.
* **System Settings (`src/views/admin/Settings.vue`)**: General, Academic, and Security settings tabs with instant feedback and toast alerts.
* **Audit Logs (`src/views/admin/AuditLogs.vue`)**: Paginated audit trails with action filtering, user identification, and inspectable payload details.

### Phase 2: Academic Structure Management (Completed & Verified)
* **Backend Resources & Hardened Endpoints**:
  * Enhanced API resources (`DepartmentResource`, `ProgramResource`, `UnitResource`, `AcademicYearResource`, `SemesterResource`, `IntakeResource`) with eager-loaded relations and count aggregations (`programs_count`, `units_count`, `classes_count`, `students_count`).
  * Enforced DB transactions, pagination, `is_current` exclusivity for academic years/semesters, and HTTP 422 safeguard responses when attempting to delete entities with active children.
  * FormRequests updated with `Rule::unique(...)->withoutTrashed()` to preserve code re-creation after soft deletions.
* **Frontend Admin Views**:
  * `Departments.vue`: Stats cards, search debounce, modal add/edit, active status toggle, safe deletion dialog.
  * `Programs.vue`: Department dropdown, academic level, duration in months, student enrollment safeguards.
  * `Units.vue`: Department linkage, credit hours, type (Core/Elective), teacher assignment safeguards.
  * `AcademicCalendar.vue`: 3 tabs (Years, Semesters, Intakes), unique codes, dates validation (`after:start_date`), `is_current` toggle.
* **Global Toast System**: Mounted `<Toast />` in `src/App.vue` providing user feedback across all views.

---

## 4. REMAINING DEVELOPMENT PLAN (STEP-BY-STEP)

### Step 3: Student & Teacher Profiles Management
* **Goal**: Complete student admissions and staff records interfaces.
* **Files**:
  * `src/views/admin/Students.vue`: Full student directory, admission details, program enrollment, guardian info, status history.
  * `src/views/admin/Teachers.vue`: Academic staff directory, department assignment, qualifications, active status.
  * `src/views/admin/Classes.vue`: Class/cohort creation mapped to programs, academic years, and semesters.

### Step 4: Unit Registration & Class Management
* **Goal**: Provide registration approval workflows and student self-service unit selection.
* **Files**:
  * `src/views/admin/Registrations.vue`: Registrar registration approvals, status changes (approved, rejected, pending).
  * `src/views/student/UnitRegistration.vue`: Student unit selection with prerequisite and maximum credit hour enforcement.
  * `src/views/admin/TeacherAssignments.vue`: Mapping teachers to units and classes.

### Step 5: Attendance & Coursework Management
* **Goal**: Daily operational tracking for academic staff and students.
* **Files**:
  * `src/views/teacher/TakeAttendance.vue`: Session creation, student roster attendance radio buttons (Present/Absent/Late/Excused).
  * `src/views/student/MyAttendance.vue`: Student attendance percentage and session breakdowns.
  * `src/views/teacher/ManageAssessments.vue`: CAT, assignment, practical creation and score entry.
  * `src/views/student/MyAssessments.vue`: Coursework results display.

### Step 6: Examinations, Grading & Results Publishing
* **Goal**: Formal assessment cycle, GPA calculations, and publication controls.
* **Files**:
  * `src/views/admin/ExamManagement.vue`: Exam periods, papers, timetable integration.
  * `src/views/admin/GradingSchemes.vue`: Institutional grading scales and boundary validations.
  * `src/views/admin/ProcessResults.vue`: Result compilation, GPA calculations, publication locks.
  * `src/views/student/MyResults.vue`: Published transcripts and semester GPA views.

### Step 7: Fee Administration & Financial Ledgers
* **Goal**: Student billing, fee structures, payments, and receipts.
* **Files**:
  * `src/views/finance/FinanceDashboard.vue`: Fee structures and financial overviews.
  * `src/views/finance/StudentLedger.vue`: Invoicing, payments (M-Pesa/Bank/Cash), receipts.
  * `src/views/finance/MyFees.vue`: Student fee balances and payment histories.

### Step 8: Admissions, Timetabling & Reports
* **Goal**: External applications, scheduling conflict resolution, and institutional analytics.
* **Files**:
  * `src/views/admin/Admissions.vue`: Application intake, document verification, admission approval.
  * `src/views/admin/Timetable.vue` & `Rooms.vue`: Room allocation, timetable slot collision avoidance.
  * `src/views/admin/Reports.vue`: Academic, financial, and admissions analytics.

---

## 5. KEY CODEBASE FILE MAP

### Backend (`C:\xampp\htdocs\emining`)
* **Routes**: `routes/api.php`
* **Core Auth**: `app/Services/AuthService.php`, `app/Http/Controllers/Api/AuthController.php`
* **Policies**: `app/Policies/*` (`DepartmentPolicy.php`, `ProgramPolicy.php`, `UnitPolicy.php`, `AcademicYearPolicy.php`, etc.)
* **Models**: `app/Models/*` (`Department.php`, `Program.php`, `Unit.php`, `AcademicYear.php`, `Semester.php`, `Intake.php`, etc.)
* **Controllers**: `app/Http/Controllers/Api/*`
* **Requests**: `app/Http/Requests/*`

### Frontend (`C:\xampp\htdocs\eminingfrontend`)
* **Router**: `src/router/index.js`, `src/router/routes/admin.js`, `src/router/routes/student.js`, `src/router/routes/teacher.js`
* **Route Access Helper**: `src/utils/routeAccess.js`
* **Composables**: `src/composables/usePermission.js`, `src/composables/useToast.js`
* **Stores**: `src/stores/*` (`auth.js`, `ui.js`, `department.js`, `program.js`, `unit.js`, `academicYear.js`, etc.)
* **API Clients**: `src/api/*` (`axios.js`, `auth.js`, `departments.js`, `programs.js`, `units.js`, `academic-years.js`, `semesters.js`, `intakes.js`, etc.)
* **Layouts**: `src/layouts/DashboardLayout.vue`, `src/layouts/AuthLayout.vue`
* **Admin Views**: `src/views/admin/*` (`Departments.vue`, `Programs.vue`, `Units.vue`, `AcademicCalendar.vue`, `Users.vue`, `Roles.vue`, `Settings.vue`, `AuditLogs.vue`)
* **Shared Components**: `src/components/common/*` (`Modal.vue`, `Pagination.vue`, `SearchInput.vue`, `ConfirmDialog.vue`, `LoadingSpinner.vue`, `EmptyState.vue`, `Toast.vue`)

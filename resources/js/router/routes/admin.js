const Departments = () => import('@/views/admin/Departments.vue');
const Programs = () => import('@/views/admin/Programs.vue');
const Units = () => import('@/views/admin/Units.vue');
const AcademicCalendar = () => import('@/views/admin/AcademicCalendar.vue');

export default [
  {
    path: 'departments',
    name: 'Departments',
    component: Departments,
    meta: { title: 'Departments', requiresAuth: true } // May need specific role meta
  },
  {
    path: 'programs',
    name: 'Programs',
    component: Programs,
    meta: { title: 'Programs', requiresAuth: true }
  },
  {
    path: 'units',
    name: 'Units',
    component: Units,
    meta: { title: 'Units', requiresAuth: true }
  },
  {
    path: 'academic-years',
    name: 'AcademicCalendar',
    component: AcademicCalendar,
    meta: { title: 'Academic Calendar', requiresAuth: true }
  }
];

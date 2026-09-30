import { computed } from 'vue';
import { useAuthStore } from '../stores/auth';
import { ROLES } from '../utils/permissions';

export function usePermission() {
    const authStore = useAuthStore();
    const user = computed(() => authStore.user);

    const can = (permission) => {
        if (!user.value || !user.value.permissions) return false;
        if (hasRole(ROLES.SUPER_ADMIN)) return true;
        return user.value.permissions.includes(permission);
    };

    const canAny = (permissions) => {
        if (!Array.isArray(permissions)) return false;
        return permissions.some(p => can(p));
    };

    const hasRole = (role) => {
        if (!user.value || !user.value.roles) return false;
        return user.value.roles.includes(role);
    };

    const hasAnyRole = (roles) => {
        if (!Array.isArray(roles)) return false;
        return roles.some(r => hasRole(r));
    };

    const isSuperAdmin = computed(() => hasRole(ROLES.SUPER_ADMIN));
    const isAdmin = computed(() => hasRole(ROLES.ADMIN) || isSuperAdmin.value);
    const isTeacher = computed(() => hasRole(ROLES.TEACHER));
    const isStudent = computed(() => hasRole(ROLES.STUDENT));
    const isFinanceOfficer = computed(() => hasRole(ROLES.FINANCE_OFFICER));
    const isRegistrar = computed(() => hasRole(ROLES.REGISTRAR));

    return {
        can,
        canAny,
        hasRole,
        hasAnyRole,
        isSuperAdmin,
        isAdmin,
        isTeacher,
        isStudent,
        isFinanceOfficer,
        isRegistrar
    };
}

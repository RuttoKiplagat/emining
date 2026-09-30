<template>
  <div class="space-y-6">
    <!-- Header -->
    <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 bg-white/60 backdrop-blur-md p-6 rounded-2xl shadow-sm border border-gray-100">
      <div>
        <h1 class="text-2xl font-bold bg-gradient-to-r from-indigo-600 to-purple-600 bg-clip-text text-transparent">Academic Calendar</h1>
        <p class="text-sm text-gray-500 mt-1">Manage academic years, semesters, and intakes</p>
      </div>
      <button 
        @click="openAddModal"
        class="inline-flex items-center justify-center px-4 py-2 bg-indigo-600 text-white text-sm font-medium rounded-xl hover:bg-indigo-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500 transition-all duration-200 transform hover:scale-[1.02] shadow-md hover:shadow-lg"
      >
        <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path></svg>
        Add {{ activeTabLabel }}
      </button>
    </div>

    <!-- Tabs -->
    <div class="bg-white p-2 rounded-2xl shadow-sm border border-gray-100 flex flex-wrap gap-2">
      <button 
        v-for="tab in tabs" 
        :key="tab.id"
        @click="activeTab = tab.id"
        class="px-6 py-2.5 rounded-xl text-sm font-medium transition-all duration-200"
        :class="activeTab === tab.id ? 'bg-indigo-50 text-indigo-700 shadow-sm' : 'text-gray-500 hover:text-gray-700 hover:bg-gray-50'"
      >
        {{ tab.label }}
      </button>
    </div>

    <!-- Data Table Card -->
    <div class="bg-white rounded-3xl shadow-sm border border-gray-100 overflow-hidden relative z-10 min-h-[400px]">
      
      <!-- Academic Years -->
      <div v-if="activeTab === 'years'" class="overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-200">
          <thead class="bg-gray-50/50">
            <tr>
              <th scope="col" class="px-6 py-4 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Name</th>
              <th scope="col" class="px-6 py-4 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Start Date</th>
              <th scope="col" class="px-6 py-4 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">End Date</th>
              <th scope="col" class="px-6 py-4 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Status</th>
              <th scope="col" class="px-6 py-4 text-right text-xs font-semibold text-gray-500 uppercase tracking-wider">Actions</th>
            </tr>
          </thead>
          <tbody class="bg-white divide-y divide-gray-100">
            <tr v-if="academicYearStore.loading" class="animate-pulse">
              <td colspan="5" class="px-6 py-12 text-center text-gray-500">Loading academic years...</td>
            </tr>
            <tr v-else-if="academicYearStore.academicYears.length === 0">
              <td colspan="5" class="px-6 py-12 text-center text-gray-500">No academic years found.</td>
            </tr>
            <tr v-for="item in academicYearStore.academicYears" :key="item.id" class="hover:bg-indigo-50/30 transition-colors duration-150">
              <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900">{{ item.name }}</td>
              <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ item.start_date || 'N/A' }}</td>
              <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ item.end_date || 'N/A' }}</td>
              <td class="px-6 py-4 whitespace-nowrap">
                <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium" :class="item.is_active ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'">
                  <span class="w-1.5 h-1.5 rounded-full mr-1.5" :class="item.is_active ? 'bg-green-500' : 'bg-red-500'"></span>
                  {{ item.is_active ? 'Active' : 'Inactive' }}
                </span>
              </td>
              <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                <button @click="openEditModal(item)" class="text-indigo-600 hover:text-indigo-900 p-2 rounded-lg hover:bg-indigo-50 mr-2"><svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg></button>
                <button @click="confirmDelete(item)" class="text-rose-600 hover:text-rose-900 p-2 rounded-lg hover:bg-rose-50"><svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg></button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Semesters -->
      <div v-if="activeTab === 'semesters'" class="overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-200">
          <thead class="bg-gray-50/50">
            <tr>
              <th scope="col" class="px-6 py-4 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Name</th>
              <th scope="col" class="px-6 py-4 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Academic Year</th>
              <th scope="col" class="px-6 py-4 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Start Date</th>
              <th scope="col" class="px-6 py-4 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">End Date</th>
              <th scope="col" class="px-6 py-4 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Status</th>
              <th scope="col" class="px-6 py-4 text-right text-xs font-semibold text-gray-500 uppercase tracking-wider">Actions</th>
            </tr>
          </thead>
          <tbody class="bg-white divide-y divide-gray-100">
            <tr v-if="semesterStore.loading || academicYearStore.loading" class="animate-pulse">
              <td colspan="6" class="px-6 py-12 text-center text-gray-500">Loading semesters...</td>
            </tr>
            <tr v-else-if="semesterStore.semesters.length === 0">
              <td colspan="6" class="px-6 py-12 text-center text-gray-500">No semesters found.</td>
            </tr>
            <tr v-for="item in semesterStore.semesters" :key="item.id" class="hover:bg-indigo-50/30 transition-colors duration-150">
              <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900">{{ item.name }}</td>
              <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ getAcademicYearName(item.academic_year_id) }}</td>
              <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ item.start_date || 'N/A' }}</td>
              <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ item.end_date || 'N/A' }}</td>
              <td class="px-6 py-4 whitespace-nowrap">
                <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium" :class="item.is_active ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'">
                  <span class="w-1.5 h-1.5 rounded-full mr-1.5" :class="item.is_active ? 'bg-green-500' : 'bg-red-500'"></span>
                  {{ item.is_active ? 'Active' : 'Inactive' }}
                </span>
              </td>
              <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                <button @click="openEditModal(item)" class="text-indigo-600 hover:text-indigo-900 p-2 rounded-lg hover:bg-indigo-50 mr-2"><svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg></button>
                <button @click="confirmDelete(item)" class="text-rose-600 hover:text-rose-900 p-2 rounded-lg hover:bg-rose-50"><svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg></button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Intakes -->
      <div v-if="activeTab === 'intakes'" class="overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-200">
          <thead class="bg-gray-50/50">
            <tr>
              <th scope="col" class="px-6 py-4 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Name</th>
              <th scope="col" class="px-6 py-4 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Start Date</th>
              <th scope="col" class="px-6 py-4 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">End Date</th>
              <th scope="col" class="px-6 py-4 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Status</th>
              <th scope="col" class="px-6 py-4 text-right text-xs font-semibold text-gray-500 uppercase tracking-wider">Actions</th>
            </tr>
          </thead>
          <tbody class="bg-white divide-y divide-gray-100">
            <tr v-if="intakeStore.loading" class="animate-pulse">
              <td colspan="5" class="px-6 py-12 text-center text-gray-500">Loading intakes...</td>
            </tr>
            <tr v-else-if="intakeStore.intakes.length === 0">
              <td colspan="5" class="px-6 py-12 text-center text-gray-500">No intakes found.</td>
            </tr>
            <tr v-for="item in intakeStore.intakes" :key="item.id" class="hover:bg-indigo-50/30 transition-colors duration-150">
              <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900">{{ item.name }}</td>
              <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ item.start_date || 'N/A' }}</td>
              <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">{{ item.end_date || 'N/A' }}</td>
              <td class="px-6 py-4 whitespace-nowrap">
                <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium" :class="item.is_active ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'">
                  <span class="w-1.5 h-1.5 rounded-full mr-1.5" :class="item.is_active ? 'bg-green-500' : 'bg-red-500'"></span>
                  {{ item.is_active ? 'Active' : 'Inactive' }}
                </span>
              </td>
              <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                <button @click="openEditModal(item)" class="text-indigo-600 hover:text-indigo-900 p-2 rounded-lg hover:bg-indigo-50 mr-2"><svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg></button>
                <button @click="confirmDelete(item)" class="text-rose-600 hover:text-rose-900 p-2 rounded-lg hover:bg-rose-50"><svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg></button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

    </div>

    <!-- Add/Edit Modal -->
    <div v-if="showModal" class="relative z-50" aria-labelledby="modal-title" role="dialog" aria-modal="true">
      <div class="fixed inset-0 bg-gray-900/40 backdrop-blur-sm transition-opacity" @click="closeModal"></div>

      <div class="fixed inset-0 z-10 w-screen overflow-y-auto">
        <div class="flex min-h-full items-end justify-center p-4 text-center sm:items-center sm:p-0">
          <div class="relative transform overflow-hidden rounded-2xl bg-white text-left shadow-2xl transition-all sm:my-8 sm:w-full sm:max-w-lg border border-gray-100">
            <div class="bg-white px-4 pb-4 pt-5 sm:p-6 sm:pb-4">
              <div class="sm:flex sm:items-start">
                <div class="mx-auto flex h-12 w-12 flex-shrink-0 items-center justify-center rounded-full bg-indigo-100 sm:mx-0 sm:h-10 sm:w-10">
                  <svg class="h-6 w-6 text-indigo-600" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121 7.5v11.25m-18 0A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75m-18 0v-7.5A2.25 2.25 0 015.25 9h13.5A2.25 2.25 0 0121 11.25v7.5" />
                  </svg>
                </div>
                <div class="mt-3 text-center sm:ml-4 sm:mt-0 sm:text-left w-full">
                  <h3 class="text-lg font-semibold leading-6 text-gray-900" id="modal-title">{{ isEditing ? 'Edit' : 'Add' }} {{ activeTabLabel }}</h3>
                  <div class="mt-4 space-y-4">
                    
                    <!-- Common Fields -->
                    <div>
                      <label for="name" class="block text-sm font-medium leading-6 text-gray-900">Name <span class="text-red-500">*</span></label>
                      <div class="mt-1">
                        <input type="text" id="name" v-model="form.name" class="block w-full rounded-xl border-0 py-2.5 px-3 text-gray-900 shadow-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-inset focus:ring-indigo-600 sm:text-sm sm:leading-6">
                      </div>
                    </div>

                    <!-- Semester Specific Fields -->
                    <div v-if="activeTab === 'semesters'">
                      <label for="academic_year_id" class="block text-sm font-medium leading-6 text-gray-900">Academic Year <span class="text-red-500">*</span></label>
                      <div class="mt-1">
                        <select id="academic_year_id" v-model="form.academic_year_id" class="block w-full rounded-xl border-0 py-2.5 px-3 text-gray-900 shadow-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-inset focus:ring-indigo-600 sm:text-sm sm:leading-6">
                          <option value="" disabled>Select an academic year</option>
                          <option v-for="ay in academicYearStore.academicYears" :key="ay.id" :value="ay.id">{{ ay.name }}</option>
                        </select>
                      </div>
                    </div>

                    <div class="grid grid-cols-2 gap-4">
                      <div>
                        <label for="start_date" class="block text-sm font-medium leading-6 text-gray-900">Start Date</label>
                        <div class="mt-1">
                          <input type="date" id="start_date" v-model="form.start_date" class="block w-full rounded-xl border-0 py-2.5 px-3 text-gray-900 shadow-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-inset focus:ring-indigo-600 sm:text-sm sm:leading-6">
                        </div>
                      </div>
                      <div>
                        <label for="end_date" class="block text-sm font-medium leading-6 text-gray-900">End Date</label>
                        <div class="mt-1">
                          <input type="date" id="end_date" v-model="form.end_date" class="block w-full rounded-xl border-0 py-2.5 px-3 text-gray-900 shadow-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-inset focus:ring-indigo-600 sm:text-sm sm:leading-6">
                        </div>
                      </div>
                    </div>

                    <div class="flex items-center">
                      <input id="is_active" v-model="form.is_active" type="checkbox" class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-600 cursor-pointer">
                      <label for="is_active" class="ml-2 block text-sm leading-6 text-gray-900 cursor-pointer">Active</label>
                    </div>

                  </div>
                </div>
              </div>
            </div>
            <div class="bg-gray-50 px-4 py-3 sm:flex sm:flex-row-reverse sm:px-6">
              <button 
                type="button" 
                @click="saveItem"
                :disabled="saving"
                class="inline-flex w-full justify-center rounded-xl bg-indigo-600 px-3 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-indigo-500 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600 sm:ml-3 sm:w-auto disabled:opacity-50 transition-colors"
              >
                <span v-if="saving">Saving...</span>
                <span v-else>Save</span>
              </button>
              <button 
                type="button" 
                @click="closeModal"
                class="mt-3 inline-flex w-full justify-center rounded-xl bg-white px-3 py-2.5 text-sm font-semibold text-gray-900 shadow-sm ring-1 ring-inset ring-gray-300 hover:bg-gray-50 sm:mt-0 sm:w-auto transition-colors"
              >
                Cancel
              </button>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, watch } from 'vue';
import { useAcademicYearStore } from '@/stores/academicYear';
import { useSemesterStore } from '@/stores/semester';
import { useIntakeStore } from '@/stores/intake';
import { useToast } from 'vue-toastification';

const academicYearStore = useAcademicYearStore();
const semesterStore = useSemesterStore();
const intakeStore = useIntakeStore();
const toast = useToast();

const tabs = [
  { id: 'years', label: 'Academic Years' },
  { id: 'semesters', label: 'Semesters' },
  { id: 'intakes', label: 'Intakes' }
];

const activeTab = ref('years');
const showModal = ref(false);
const isEditing = ref(false);
const saving = ref(false);

const form = ref({
  id: null,
  name: '',
  academic_year_id: '',
  start_date: '',
  end_date: '',
  is_active: true
});

const activeTabLabel = computed(() => {
  if (activeTab.value === 'years') return 'Academic Year';
  if (activeTab.value === 'semesters') return 'Semester';
  return 'Intake';
});

onMounted(async () => {
  await Promise.all([
    academicYearStore.fetchAcademicYears(),
    semesterStore.fetchSemesters(),
    intakeStore.fetchIntakes()
  ]);
});

const getAcademicYearName = (id) => {
  const ay = academicYearStore.academicYears.find(a => a.id === id);
  return ay ? ay.name : 'Unknown';
};

const openAddModal = () => {
  isEditing.value = false;
  form.value = { 
    id: null, 
    name: '', 
    academic_year_id: '', 
    start_date: '', 
    end_date: '', 
    is_active: true 
  };
  showModal.value = true;
};

const openEditModal = (item) => {
  isEditing.value = true;
  form.value = { ...item };
  showModal.value = true;
};

const closeModal = () => {
  showModal.value = false;
};

const saveItem = async () => {
  if (!form.value.name) {
    if(toast) toast.error('Name is required');
    return;
  }
  if (activeTab.value === 'semesters' && !form.value.academic_year_id) {
    if(toast) toast.error('Academic Year is required for a semester');
    return;
  }
  
  saving.value = true;
  try {
    let storeToUse;
    if (activeTab.value === 'years') storeToUse = academicYearStore;
    else if (activeTab.value === 'semesters') storeToUse = semesterStore;
    else storeToUse = intakeStore;

    if (isEditing.value) {
      if(activeTab.value === 'years') await storeToUse.updateAcademicYear(form.value.id, form.value);
      else if(activeTab.value === 'semesters') await storeToUse.updateSemester(form.value.id, form.value);
      else await storeToUse.updateIntake(form.value.id, form.value);
      if(toast) toast.success(`${activeTabLabel.value} updated successfully`);
    } else {
      if(activeTab.value === 'years') await storeToUse.createAcademicYear(form.value);
      else if(activeTab.value === 'semesters') await storeToUse.createSemester(form.value);
      else await storeToUse.createIntake(form.value);
      if(toast) toast.success(`${activeTabLabel.value} created successfully`);
    }
    closeModal();
  } catch (error) {
    if(toast) toast.error(error.message || `Failed to save ${activeTabLabel.value.toLowerCase()}`);
  } finally {
    saving.value = false;
  }
};

const confirmDelete = async (item) => {
  if (confirm(`Are you sure you want to delete ${item.name}?`)) {
    try {
      if (activeTab.value === 'years') await academicYearStore.deleteAcademicYear(item.id);
      else if (activeTab.value === 'semesters') await semesterStore.deleteSemester(item.id);
      else await intakeStore.deleteIntake(item.id);
      
      if(toast) toast.success(`${activeTabLabel.value} deleted successfully`);
    } catch (error) {
      if(toast) toast.error(error.message || `Failed to delete ${activeTabLabel.value.toLowerCase()}`);
    }
  }
};
</script>

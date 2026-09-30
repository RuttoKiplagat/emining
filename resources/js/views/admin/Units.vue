<template>
  <div class="space-y-6">
    <!-- Header -->
    <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 bg-white/60 backdrop-blur-md p-6 rounded-2xl shadow-sm border border-gray-100">
      <div>
        <h1 class="text-2xl font-bold bg-gradient-to-r from-indigo-600 to-purple-600 bg-clip-text text-transparent">Units</h1>
        <p class="text-sm text-gray-500 mt-1">Manage academic units and modules</p>
      </div>
      <button 
        @click="openAddModal"
        class="inline-flex items-center justify-center px-4 py-2 bg-indigo-600 text-white text-sm font-medium rounded-xl hover:bg-indigo-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500 transition-all duration-200 transform hover:scale-[1.02] shadow-md hover:shadow-lg"
      >
        <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path></svg>
        Add Unit
      </button>
    </div>

    <!-- Data Table Card -->
    <div class="bg-white rounded-3xl shadow-sm border border-gray-100 overflow-hidden relative z-10">
      <div class="p-6 border-b border-gray-100 flex flex-col sm:flex-row justify-between items-center gap-4">
        <div class="relative w-full sm:w-72">
          <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
            <svg class="h-5 w-5 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" />
            </svg>
          </div>
          <input 
            v-model="searchQuery" 
            type="text" 
            class="block w-full pl-10 pr-3 py-2.5 border border-gray-200 rounded-xl leading-5 bg-gray-50 placeholder-gray-400 focus:outline-none focus:bg-white focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 sm:text-sm transition-all duration-200" 
            placeholder="Search units..." 
          />
        </div>
      </div>
      
      <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-gray-200">
          <thead class="bg-gray-50/50">
            <tr>
              <th scope="col" class="px-6 py-4 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Code</th>
              <th scope="col" class="px-6 py-4 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Name</th>
              <th scope="col" class="px-6 py-4 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Program</th>
              <th scope="col" class="px-6 py-4 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Credits</th>
              <th scope="col" class="px-6 py-4 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Status</th>
              <th scope="col" class="px-6 py-4 text-right text-xs font-semibold text-gray-500 uppercase tracking-wider">Actions</th>
            </tr>
          </thead>
          <tbody class="bg-white divide-y divide-gray-100">
            <tr v-if="unitStore.loading || programStore.loading" class="animate-pulse">
              <td colspan="6" class="px-6 py-12 text-center text-gray-500">Loading units...</td>
            </tr>
            <tr v-else-if="filteredUnits.length === 0">
              <td colspan="6" class="px-6 py-12 text-center text-gray-500 flex flex-col items-center">
                <svg class="w-12 h-12 text-gray-300 mb-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"></path></svg>
                No units found.
              </td>
            </tr>
            <tr 
              v-for="unit in filteredUnits" 
              :key="unit.id" 
              class="hover:bg-indigo-50/30 transition-colors duration-150 group"
            >
              <td class="px-6 py-4 whitespace-nowrap">
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-md text-sm font-medium bg-gray-100 text-gray-800 border border-gray-200">
                  {{ unit.code }}
                </span>
              </td>
              <td class="px-6 py-4 whitespace-nowrap">
                <div class="text-sm font-medium text-gray-900 group-hover:text-indigo-600 transition-colors">{{ unit.name }}</div>
              </td>
              <td class="px-6 py-4 whitespace-nowrap">
                <div class="text-sm text-gray-500">{{ getProgramName(unit.program_id) }}</div>
              </td>
              <td class="px-6 py-4 whitespace-nowrap">
                <div class="text-sm text-gray-900">{{ unit.credits }}</div>
              </td>
              <td class="px-6 py-4 whitespace-nowrap">
                <span 
                  class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium"
                  :class="unit.is_active ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'"
                >
                  <span class="w-1.5 h-1.5 rounded-full mr-1.5" :class="unit.is_active ? 'bg-green-500' : 'bg-red-500'"></span>
                  {{ unit.is_active ? 'Active' : 'Inactive' }}
                </span>
              </td>
              <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                <button 
                  @click="openEditModal(unit)"
                  class="text-indigo-600 hover:text-indigo-900 p-2 rounded-lg hover:bg-indigo-50 transition-colors mr-2"
                  title="Edit"
                >
                  <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg>
                </button>
                <button 
                  @click="confirmDelete(unit)"
                  class="text-rose-600 hover:text-rose-900 p-2 rounded-lg hover:bg-rose-50 transition-colors"
                  title="Delete"
                >
                  <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                </button>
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
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253" />
                  </svg>
                </div>
                <div class="mt-3 text-center sm:ml-4 sm:mt-0 sm:text-left w-full">
                  <h3 class="text-lg font-semibold leading-6 text-gray-900" id="modal-title">{{ isEditing ? 'Edit Unit' : 'Add Unit' }}</h3>
                  <div class="mt-4 space-y-4">
                    <div class="grid grid-cols-2 gap-4">
                      <div>
                        <label for="code" class="block text-sm font-medium leading-6 text-gray-900">Code <span class="text-red-500">*</span></label>
                        <div class="mt-1">
                          <input type="text" id="code" v-model="form.code" class="block w-full rounded-xl border-0 py-2.5 px-3 text-gray-900 shadow-sm ring-1 ring-inset ring-gray-300 placeholder:text-gray-400 focus:ring-2 focus:ring-inset focus:ring-indigo-600 sm:text-sm sm:leading-6 transition-shadow" placeholder="e.g. CS101">
                        </div>
                      </div>
                      <div>
                        <label for="credits" class="block text-sm font-medium leading-6 text-gray-900">Credits <span class="text-red-500">*</span></label>
                        <div class="mt-1">
                          <input type="number" id="credits" v-model="form.credits" min="1" max="10" class="block w-full rounded-xl border-0 py-2.5 px-3 text-gray-900 shadow-sm ring-1 ring-inset ring-gray-300 placeholder:text-gray-400 focus:ring-2 focus:ring-inset focus:ring-indigo-600 sm:text-sm sm:leading-6 transition-shadow" placeholder="e.g. 3">
                        </div>
                      </div>
                    </div>
                    <div>
                      <label for="name" class="block text-sm font-medium leading-6 text-gray-900">Name <span class="text-red-500">*</span></label>
                      <div class="mt-1">
                        <input type="text" id="name" v-model="form.name" class="block w-full rounded-xl border-0 py-2.5 px-3 text-gray-900 shadow-sm ring-1 ring-inset ring-gray-300 placeholder:text-gray-400 focus:ring-2 focus:ring-inset focus:ring-indigo-600 sm:text-sm sm:leading-6 transition-shadow" placeholder="e.g. Introduction to Programming">
                      </div>
                    </div>
                    <div>
                      <label for="program_id" class="block text-sm font-medium leading-6 text-gray-900">Program <span class="text-red-500">*</span></label>
                      <div class="mt-1">
                        <select id="program_id" v-model="form.program_id" class="block w-full rounded-xl border-0 py-2.5 px-3 text-gray-900 shadow-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-inset focus:ring-indigo-600 sm:text-sm sm:leading-6">
                          <option value="" disabled>Select a program</option>
                          <option v-for="prog in programStore.programs" :key="prog.id" :value="prog.id">{{ prog.name }}</option>
                        </select>
                      </div>
                    </div>
                    <div>
                      <label for="description" class="block text-sm font-medium leading-6 text-gray-900">Description</label>
                      <div class="mt-1">
                        <textarea id="description" v-model="form.description" rows="3" class="block w-full rounded-xl border-0 py-2.5 px-3 text-gray-900 shadow-sm ring-1 ring-inset ring-gray-300 placeholder:text-gray-400 focus:ring-2 focus:ring-inset focus:ring-indigo-600 sm:text-sm sm:leading-6 transition-shadow"></textarea>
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
                @click="saveUnit"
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
import { ref, computed, onMounted } from 'vue';
import { useUnitStore } from '@/stores/unit';
import { useProgramStore } from '@/stores/program';
import { useToast } from 'vue-toastification';

const unitStore = useUnitStore();
const programStore = useProgramStore();
const toast = useToast();

const searchQuery = ref('');
const showModal = ref(false);
const isEditing = ref(false);
const saving = ref(false);

const form = ref({
  id: null,
  program_id: '',
  code: '',
  name: '',
  credits: 3,
  description: '',
  is_active: true
});

onMounted(async () => {
  await Promise.all([
    unitStore.fetchUnits(),
    programStore.fetchPrograms()
  ]);
});

const filteredUnits = computed(() => {
  if (!searchQuery.value) return unitStore.units;
  const lowerQuery = searchQuery.value.toLowerCase();
  return unitStore.units.filter(u => 
    u.name.toLowerCase().includes(lowerQuery) || 
    u.code.toLowerCase().includes(lowerQuery)
  );
});

const getProgramName = (id) => {
  const prog = programStore.programs.find(p => p.id === id);
  return prog ? prog.name : 'Unknown';
};

const openAddModal = () => {
  isEditing.value = false;
  form.value = { id: null, program_id: '', code: '', name: '', credits: 3, description: '', is_active: true };
  showModal.value = true;
};

const openEditModal = (unit) => {
  isEditing.value = true;
  form.value = { ...unit };
  showModal.value = true;
};

const closeModal = () => {
  showModal.value = false;
};

const saveUnit = async () => {
  if (!form.value.code || !form.value.name || !form.value.program_id || !form.value.credits) {
    if(toast) toast.error('Code, Name, Credits and Program are required');
    return;
  }
  
  saving.value = true;
  try {
    if (isEditing.value) {
      await unitStore.updateUnit(form.value.id, form.value);
      if(toast) toast.success('Unit updated successfully');
    } else {
      await unitStore.createUnit(form.value);
      if(toast) toast.success('Unit created successfully');
    }
    closeModal();
  } catch (error) {
    if(toast) toast.error(error.message || 'Failed to save unit');
  } finally {
    saving.value = false;
  }
};

const confirmDelete = async (unit) => {
  if (confirm(`Are you sure you want to delete ${unit.name}?`)) {
    try {
      await unitStore.deleteUnit(unit.id);
      if(toast) toast.success('Unit deleted successfully');
    } catch (error) {
      if(toast) toast.error(error.message || 'Failed to delete unit');
    }
  }
};
</script>

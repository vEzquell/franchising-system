<script setup>
    import { computed, ref } from 'vue'
    import { Upload, ScanLine } from 'lucide-vue-next'
    import ScannerCapture from './ScannerCapture.vue'

    const files = defineModel({ type: Array, default: () => [] })
    const reused = defineModel('reused', { type: Array, default: () => [] })
    const emit = defineEmits(['preview', 'preview-all', 'preview-file', 'removed'])
    const props = defineProps({
        errors: { type: Object, default: () => ({}) },
        defaultName: { type: String, default: '' },
        maxNameLength: { type: Number, default: 255 },
        maxFiles: { type: Number, default: 10 },
        maxTotalMegabytes: { type: Number, default: 6 },
        requirements: { type: Array, default: () => [] },
        showOtherAttachments: { type: Boolean, default: true },
        correction: Boolean,
        filing: Boolean,
        saved: { type: Object, default: () => ({}) },
        saveRequiredDocument: Function,
        savingDocument: Boolean,
        canPreviewAll: Boolean,
    })

    const name = ref(props.defaultName)
    const input = ref(null)
    const scanOpen = ref(false)
    const scanRequirement = ref(null)
    const optionalOpen = ref(false)
    const formError = ref('')
    const indexedFiles = computed(() => files.value.map((item, index) => ({ item, index })))
    const requiredFiles = computed(() => new Map(indexedFiles.value
        .filter(({ item }) => item.requirementKey)
        .map(entry => [entry.item.requirementKey, entry])))
    const otherFiles = computed(() => indexedFiles.value.filter(({ item }) => !item.requirementKey))
    const queuedSize = computed(() => files.value.reduce((total, item) => total + item.file.size, 0))
    const replacing = computed(() => requiredFiles.value.get(scanRequirement.value?.key))
    const saveRequiredScan = computed(() => props.saveRequiredDocument && scanRequirement.value
        ? file => props.saveRequiredDocument(scanRequirement.value, file)
        : undefined)
    const scanSlots = computed(() => saveRequiredScan.value ? 1 : props.maxFiles - files.value.length + (replacing.value ? 1 : 0))

    function requiredActionsDisabled(requirement) {
        return props.savingDocument || (!props.saveRequiredDocument && files.value.length >= props.maxFiles && !requiredFiles.value.has(requirement.key))
    }
    const scanDate = new Intl.DateTimeFormat('en-PH', { dateStyle: 'medium', timeZone: 'Asia/Manila' })

    function metadataValid() {
        formError.value = ''
        if (!name.value.trim()) { formError.value = 'Enter the document name first.'; return false }
        return true
    }

    function upload() {
        if (metadataValid()) input.value.click()
    }

    function scan(requirement = null) {
        if (!requirement && !metadataValid()) return
        formError.value = ''
        scanRequirement.value = requirement
        scanOpen.value = true
    }

    function add(selected, requirement = null) {
        formError.value = ''
        const existing = requirement ? requiredFiles.value.get(requirement.key) : undefined
        const count = files.value.length - (existing ? 1 : 0)
        if (count + selected.length > props.maxFiles) {
            formError.value = `Maximum ${props.maxFiles} attachments. Remove some files and try again.`
        } else if (selected.some(file => file.size > 5 * 1024 * 1024)) {
            formError.value = 'Each attachment must be no larger than 5 MB.'
        } else if (selected.some(file => !['application/pdf', 'image/jpeg', 'image/png'].includes(file.type))) {
            formError.value = 'Choose PDF, JPG, or PNG files.'
        } else if (queuedSize.value - (existing?.item.file.size ?? 0) + selected.reduce((total, file) => total + file.size, 0) > props.maxTotalMegabytes * 1024 * 1024) {
            formError.value = `Attachments must total no more than ${props.maxTotalMegabytes} MB.`
        }

        if (formError.value) return false

        const newFiles = selected.map(file => ({
            file,
            document_name: (requirement?.label ?? `${name.value.trim()}${selected.length > 1 ? ` - ${file.name}` : ''}`).slice(0, props.maxNameLength),
            ...(requirement ? { requirementKey: requirement.key } : {}),
        }))

        if (existing) files.value.splice(existing.index, 1, ...newFiles)
        else files.value.push(...newFiles)
        if (props.filing && newFiles.length) emit('preview-file', newFiles[0])

        return true
    }

    async function addUpload(event, requirement = null) {
        const selected = Array.from(event.target.files)
        event.target.value = ''
        if (!selected.length) return

        if (requirement && props.saveRequiredDocument) {
            formError.value = ''
            try {
                await props.saveRequiredDocument(requirement, selected[0])
            } catch (error) {
                formError.value = error.message
            }
            return
        }

        add(selected, requirement)
    }

    function addScan(selected) {
        if (add(selected, scanRequirement.value) && scanRequirement.value) scanOpen.value = false
    }

    function remove(index) {
        files.value.splice(index, 1)
        formError.value = ''
        emit('removed')
    }
</script>
<template>
    <div class="mt-4 space-y-4 rounded-lg border border-brand-100 p-4">
        <section v-if="requirements.length || (filing && canPreviewAll)" :aria-label="requirements.length ? 'Required documents' : 'Attachment preview actions'">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h3 v-if="requirements.length" class="font-semibold text-brand-900">{{ correction ? 'Missing documents' : 'Required documents' }}</h3>
                <button v-if="filing && canPreviewAll" type="button" class="admin-page-button ml-auto text-sm" @click="emit('preview-all')">Preview all attachments</button>
            </div>
            <p v-if="savingDocument && !scanOpen" role="status" class="mt-2 text-sm text-slate-600">Saving document...</p>
            <ul v-if="requirements.length" class="mt-2 divide-y divide-brand-50">
                <li v-for="requirement in requirements" :key="requirement.key" class="space-y-1 py-2">
                    <div class="flex flex-wrap items-start justify-between gap-x-3 gap-y-2">
                        <div class="min-w-0 flex-1 basis-28 text-sm">
                            <p class="break-words font-medium text-slate-800">{{ requirement.label }}</p>
                            <p v-if="requiredFiles.has(requirement.key)" class="break-words text-xs text-emerald-700">{{ filing ? 'New scan queued' : (correction ? requiredFiles.get(requirement.key).item.file.name : 'Scanned') }}</p>
                            <p v-else-if="filing && saved[requirement.key]?.saved_at" class="text-xs text-slate-600">
                                Saved {{ scanDate.format(new Date(saved[requirement.key].saved_at)) }}
                            </p>
                            <p v-else-if="filing && !saved[requirement.key]" class="text-xs text-slate-600">No saved scan</p>
                            <p v-else-if="correction" class="text-xs text-slate-600">No file attached</p>
                        </div>
                        <div class="ml-auto flex shrink-0 items-center gap-2">
                            <label v-if="correction || filing" class="admin-page-button h-9 w-24 cursor-pointer justify-center text-sm focus-within:ring-2 focus-within:ring-brand-600" :class="requiredActionsDisabled(requirement) && 'pointer-events-none opacity-50'">
                                Upload
                                <input type="file" accept=".pdf,.jpg,.jpeg,.png" class="sr-only" :aria-label="`Upload ${requirement.label}`"
                                    :disabled="requiredActionsDisabled(requirement)" @change="addUpload($event, requirement)" />
                            </label>
                            <button type="button" :disabled="requiredActionsDisabled(requirement)" class="inline-flex h-9 w-24 items-center justify-center gap-1.5 rounded-lg border border-brand-200 text-sm text-brand-900 disabled:opacity-50" :aria-label="`${requiredFiles.has(requirement.key) || saved[requirement.key] ? 'Rescan' : 'Scan'} ${requirement.label}`" @click="scan(requirement)">
                                <ScanLine aria-hidden="true" class="h-4 w-4" />
                                {{ requiredFiles.has(requirement.key) || saved[requirement.key] ? 'Rescan' : 'Scan' }}
                            </button>
                        </div>
                    </div>
                    <div v-if="requiredFiles.has(requirement.key) || (filing && saved[requirement.key])" class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs">
                        <label v-if="filing && saved[requirement.key] && !requiredFiles.has(requirement.key)" class="inline-flex items-center gap-1.5 text-slate-700">
                            <input v-model="reused" type="checkbox" :value="requirement.key" />
                            Use saved scan
                        </label>
                        <button v-if="filing && saved[requirement.key]" type="button" class="font-semibold text-brand-900 underline" @click="emit('preview', saved[requirement.key])">Preview saved scan</button>
                        <button v-if="filing && requiredFiles.has(requirement.key)" type="button" class="font-semibold text-brand-900 underline" @click="emit('preview-file', requiredFiles.get(requirement.key).item)">Preview new scan</button>
                        <button v-if="requiredFiles.has(requirement.key)" type="button" class="text-red-700 underline" :aria-label="`Remove scan for ${requirement.label}`" @click="remove(requiredFiles.get(requirement.key).index)">Remove</button>
                    </div>
                    <template v-if="requiredFiles.has(requirement.key)">
                        <p v-for="key in [`attachments.${requiredFiles.get(requirement.key).index}.file`, `attachments.${requiredFiles.get(requirement.key).index}.document_name`]" :key="key" role="alert" class="text-sm text-red-600">{{ errors[key] }}</p>
                    </template>
                </li>
            </ul>
        </section>

        <section v-if="showOtherAttachments" class="space-y-3">
            <button v-if="filing" type="button" :aria-expanded="optionalOpen" class="font-semibold text-brand-900 underline" @click="optionalOpen = !optionalOpen">
                {{ optionalOpen ? 'Hide other documents' : 'Add other documents' }}<template v-if="otherFiles.length"> ({{ otherFiles.length }} queued)</template>
            </button>
            <h3 v-else class="font-semibold text-brand-900">{{ correction ? 'Other documents' : 'Attachments' }}</h3>
            <template v-if="!filing || optionalOpen">
            <div><label for="attachment-document-name" class="mb-2 block text-sm font-medium">Document name</label><input v-uppercase id="attachment-document-name" v-model="name" :maxlength="maxNameLength" placeholder="e.g. 2026 franchise certificate" class="w-full rounded-lg border border-brand-300 px-3 py-2 text-sm" /></div>
            <div class="flex flex-wrap gap-3"><button type="button" :disabled="files.length >= maxFiles" class="inline-flex items-center gap-2 rounded-lg border border-brand-300 px-4 py-2 text-sm text-brand-900 disabled:opacity-50" @click="upload"><Upload class="h-4 w-4" /> Upload files</button><button type="button" :disabled="files.length >= maxFiles" class="inline-flex items-center gap-2 rounded-lg bg-brand-700 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50" @click="scan()"><ScanLine class="h-4 w-4" /> Scan documents</button></div>
            <input ref="input" type="file" multiple accept=".pdf,.jpg,.jpeg,.png" class="hidden" @change="addUpload" />
            <p class="text-xs text-gray-500">PDF, JPG, or PNG, up to 5 MB each, {{ maxFiles }} files and {{ maxTotalMegabytes }} MB total. Uploads and scans are saved only when you submit.</p>
            <div v-for="{ item, index } in otherFiles" :key="index" class="space-y-2 border-t border-brand-50 pt-3">
                <p class="break-words text-xs text-gray-500">{{ item.file.name }} ({{ Math.ceil(item.file.size / 1024) }} KB)</p>
                <label :for="`queued-name-${index}`" class="block text-sm">Document name</label><input v-uppercase :id="`queued-name-${index}`" v-model="item.document_name" required :maxlength="maxNameLength" class="w-full rounded-lg border border-brand-300 px-3 py-2 text-sm" />
                <p v-for="key in [`attachments.${index}.file`, `attachments.${index}.document_name`]" :key="key" role="alert" class="text-sm text-red-600">{{ errors[key] }}</p>
                <button type="button" class="text-sm text-red-700 underline" @click="remove(index)">Remove</button>
                <button v-if="filing" type="button" class="ml-3 text-sm text-brand-900 underline" @click="emit('preview-file', item)">Preview</button>
            </div>
            </template>
        </section>
        <p v-if="formError && !scanOpen" role="alert" class="text-sm text-red-600">{{ formError }}</p>
        <p v-if="errors.attachments" role="alert" class="text-sm text-red-600">{{ errors.attachments }}</p>
        <ScannerCapture v-model:open="scanOpen" :remaining="scanSlots" :queue-error="formError" :document-name="scanRequirement?.label" :save-scan="saveRequiredScan" @scanned="addScan" />
    </div>
</template>


<script setup>
import { LayoutDashboard } from 'lucide-vue-next'
import AdminPageHeading from '@/Components/AdminPageHeading.vue'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import { Head } from '@inertiajs/vue3'
</script>

<template>
    <AuthenticatedLayout>
        <Head title="Admin Dashboard" />
        <div class="admin-page">
            <section class="admin-panel">
                <div class="admin-panel-header">
                    <AdminPageHeading title="Admin Dashboard" :icon="LayoutDashboard">
                        Welcome to the Franchising Management System.
                    </AdminPageHeading>
                </div>
            </section>
        </div>
    </AuthenticatedLayout>
</template>

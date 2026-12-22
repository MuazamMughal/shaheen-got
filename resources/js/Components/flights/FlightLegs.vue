<script setup>
/**
 * The legs of a flight (one for one-way, outbound + return for return trips),
 * from the `legs` array the server sends (Flight::legs()).
 */
import { PaperAirplaneIcon } from '@heroicons/vue/24/solid';

defineProps({
    legs: { type: Array, required: true },
    tripDays: { type: Number, default: null },
    dark: { type: Boolean, default: false }, // on a navy background
});
</script>

<template>
    <div class="space-y-3">
        <div
            v-for="(leg, i) in legs" :key="leg.label"
            :class="['grid gap-x-4 gap-y-1 rounded-xl px-4 py-3 sm:grid-cols-[7rem_1fr_1fr_auto] sm:items-center', dark ? 'bg-white/10' : 'bg-slate-50 ring-1 ring-slate-200/70']"
        >
            <p :class="['flex flex-wrap items-center gap-x-2 text-xs font-semibold uppercase tracking-wide', dark ? 'text-tertiary' : 'text-secondary']">
                <PaperAirplaneIcon :class="['size-4', i === 0 ? '-rotate-12' : 'rotate-[200deg]']" /> {{ leg.label }}
                <span v-if="leg.from" :class="['block w-full text-[11px] font-medium normal-case', dark ? 'text-white/70' : 'text-slate-500']">{{ leg.from }} → {{ leg.to }}</span>
            </p>
            <p :class="dark ? 'text-white' : 'text-slate-900'">
                <span :class="['block text-[11px] uppercase', dark ? 'text-white/60' : 'text-slate-500']">Departs</span>
                <span class="font-semibold">{{ leg.departure_date_label }} · {{ leg.departure_time }}</span>
            </p>
            <p :class="dark ? 'text-white' : 'text-slate-900'">
                <span :class="['block text-[11px] uppercase', dark ? 'text-white/60' : 'text-slate-500']">Arrives</span>
                <span class="font-semibold">{{ leg.arrival_date_label }} · {{ leg.arrival_time }}</span>
            </p>
            <p :class="['text-sm sm:text-right', dark ? 'text-white' : 'text-slate-900']">
                <span class="font-display font-bold">{{ leg.flight_code }}</span>
                <span :class="['block text-xs', dark ? 'text-white/70' : 'text-slate-500']">Bag: {{ leg.baggage }}</span>
                <span :class="['block text-xs font-semibold', leg.meal ? (dark ? 'text-emerald-300' : 'text-emerald-600') : (dark ? 'text-rose-300' : 'text-rose-600')]">Meal: {{ leg.meal ? 'YES' : 'NO' }}</span>
            </p>
        </div>
        <p v-if="tripDays" :class="['text-sm', dark ? 'text-white/80' : 'text-slate-600']">Trip length: <strong>{{ tripDays }} days</strong></p>
    </div>
</template>

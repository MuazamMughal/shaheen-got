<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import {
    ArrowLeftIcon, MapIcon, CalendarDaysIcon, BanknotesIcon, TicketIcon,
    PaperAirplaneIcon, ClockIcon, DocumentDuplicateIcon,
} from '@heroicons/vue/24/outline';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import Button from '@/Components/ui/Button.vue';
import Input from '@/Components/ui/Input.vue';
import Select from '@/Components/ui/Select.vue';
import TimeInput from '@/Components/ui/TimeInput.vue';
import { usePermissions } from '@/Composables/usePermissions';
import { formatPKR } from '@/Composables/useMoney';
import { focusFirstError, rules as r, today, useValidation } from '@/Composables/useValidation';

const props = defineProps({
    flight: { type: Object, default: null },
    isDuplicate: { type: Boolean, default: false },
    options: { type: Object, required: true },
});

const { can, canViewPrices } = usePermissions();
const editing = computed(() => !!props.flight?.id);
const showPrices = canViewPrices();

const f = props.flight ?? {};
const form = useForm({
    category_id: f.category_id ?? '',
    sector_id: f.sector_id ?? '',
    airline_id: f.airline_id ?? '',
    departure_date: f.departure_date ?? '',
    arrival_date: f.arrival_date ?? '',
    flight_code: f.flight_code ?? '',
    departure_time: f.departure_time ?? '',
    arrival_time: f.arrival_time ?? '',
    baggage_type_id: f.baggage_type_id ?? '',
    return_flight_code: f.return_flight_code ?? '',
    return_departure_date: f.return_departure_date ?? '',
    return_departure_time: f.return_departure_time ?? '',
    return_arrival_date: f.return_arrival_date ?? '',
    return_arrival_time: f.return_arrival_time ?? '',
    return_baggage_type_id: f.return_baggage_type_id ?? '',
    meal: f.meal ?? false,
    return_meal: f.return_meal ?? f.meal ?? false,
    ...(showPrices ? {
        fare_price: f.fare_price ?? '',
        adult_price: f.adult_price ?? '',
        child_price: f.child_price ?? '',
        infant_price: f.infant_price ?? '',
    } : {}),
    total_seats: f.total_seats ?? '',
    pnr: f.pnr ?? '',
    publish: false,
});

// Sub categories follow the chosen main category.
const sectorOptions = computed(() => props.options.sectors.filter((s) => s.category_id === Number(form.category_id)));
watch(() => form.category_id, () => {
    if (!sectorOptions.value.some((s) => s.value === Number(form.sector_id))) form.sector_id = '';
});
const selectedSector = computed(() => props.options.sectors.find((s) => s.value === Number(form.sector_id)));
const isReturn = computed(() => selectedSector.value?.trip_type === 'return');

// 12 / 24 hour format. Clicking a format also fills default times when empty.
const DEFAULT_TIMES = { departure: '10:00', arrival: '14:00' };
const TIME_FIELDS = [['departure_time', 'departure'], ['arrival_time', 'arrival'], ['return_departure_time', 'departure'], ['return_arrival_time', 'arrival']];
const timeFormat = ref('24');
onMounted(() => {
    try { timeFormat.value = localStorage.getItem('flight-time-format') ?? '24'; } catch { /* storage blocked */ }
});
function setTimeFormat(fmt) {
    timeFormat.value = fmt;
    try { localStorage.setItem('flight-time-format', fmt); } catch { /* storage blocked */ }
    for (const [field, kind] of TIME_FIELDS) {
        if (field.startsWith('return_') && !isReturn.value) continue;
        if (!form[field]) form[field] = DEFAULT_TIMES[kind];
    }
}

// Each date can't be before the one above it: nudge later dates forward when an earlier one moves.
const DATE_CHAIN = ['departure_date', 'arrival_date', 'return_departure_date', 'return_arrival_date'];
DATE_CHAIN.slice(0, -1).forEach((field, i) => {
    watch(() => form[field], (d) => {
        const next = DATE_CHAIN[i + 1];
        if (!d || (next.startsWith('return_') && !isReturn.value)) return;
        // Only fill the return departure once the admin has started on the return leg.
        if (next === 'return_departure_date' && !form[next]) return;
        if (!form[next] || form[next] < d) form[next] = d;
    });
});

// Return bag usually matches the outbound one: copy it until the admin picks another.
watch(() => form.baggage_type_id, (bag, old) => {
    if (!form.return_baggage_type_id || form.return_baggage_type_id === old) form.return_baggage_type_id = bag;
});

// Days on a return trip, counting both the departure and the return day (matches Flight::tripDays()).
const tripDays = computed(() => {
    if (!isReturn.value || !form.departure_date || !form.return_departure_date) return null;
    const days = Math.round((Date.parse(form.return_departure_date) - Date.parse(form.departure_date)) / 86400000) + 1;
    return days > 0 ? days : null;
});

function copyFareToSeats() {
    form.adult_price = form.fare_price;
    form.child_price = form.fare_price;
}

// Live preview of the agent listing row.
const dmy = (d) => (d ? d.split('-').reverse().join('-') : 'dd-mm-yyyy');
const bagLabel = (id) => props.options.baggageTypes.find((b) => b.value === Number(id))?.label;
const preview = computed(() => ({
    airline: props.options.airlines.find((a) => a.value === Number(form.airline_id)),
    legs: [
        { label: isReturn.value ? 'Outbound' : 'Flight', code: form.flight_code, dep: dmy(form.departure_date), depTime: form.departure_time, arr: dmy(form.arrival_date), arrTime: form.arrival_time, bag: bagLabel(form.baggage_type_id), meal: form.meal },
        ...(isReturn.value ? [{ label: 'Return', code: form.return_flight_code, dep: dmy(form.return_departure_date), depTime: form.return_departure_time, arr: dmy(form.return_arrival_date), arrTime: form.return_arrival_time, bag: bagLabel(form.return_baggage_type_id), meal: form.return_meal }] : []),
    ],
}));

// The return meal follows the outbound one until the admin sets it.
watch(() => form.meal, (meal, old) => {
    if (form.return_meal === old) form.return_meal = meal;
});

const title = computed(() => (editing.value ? `Edit flight ${props.flight.flight_codes ?? props.flight.flight_code}` : props.isDuplicate ? 'Duplicate flight' : 'Add flight'));

// Mirrors FlightRequest.
const price = (label) => [r.required(`Enter the ${label}.`), r.integer({ min: 0, max: 10000000 }, `${label[0].toUpperCase()}${label.slice(1)} must be a whole amount from 0 to 10,000,000.`)];
const minSeats = Math.max(1, Number(f.seats_confirmed ?? 0));
const onReturn = (rules) => rules.map((rule) => (v) => (isReturn.value ? rule(v) : null));
// On a same-day leg the plane must land after it takes off.
const landsAfter = (depDate, arrDate, depTime) => (v) => (
    v && form[depTime] && form[depDate] && form[depDate] === form[arrDate] && v <= form[depTime]
        ? 'Must be after the departure time on the same day. For an overnight flight, set the next day as the arrival date.'
        : null
);
const { validate } = useValidation(form, {
    category_id: [r.required('Choose a main category.')],
    sector_id: [r.required('Choose a sector.')],
    airline_id: [r.required('Choose an airline.')],
    departure_date: [
        r.required('Choose the departure date.'),
        ...(editing.value ? [] : [r.dateAfterOrEqual(today, 'Departure date cannot be in the past.')]),
    ],
    arrival_date: [r.required('Choose the arrival date.'), r.dateAfterOrEqual(() => form.departure_date, 'Arrival date must be on or after the departure date.')],
    flight_code: [r.required('Enter the flight number, e.g. SV801.'), r.max(60)],
    departure_time: [r.required('Choose the departure time.')],
    arrival_time: [r.required('Choose the arrival time.'), landsAfter('departure_date', 'arrival_date', 'departure_time')],
    baggage_type_id: [r.required('Choose a bag type.')],
    return_flight_code: onReturn([r.required('Enter the return flight number, e.g. SV800.'), r.max(60)]),
    return_departure_date: onReturn([r.required('Choose the return departure date.'), r.dateAfterOrEqual(() => form.arrival_date, 'The return flight cannot leave before the outbound flight arrives.')]),
    return_departure_time: onReturn([r.required('Choose the return departure time.')]),
    return_arrival_date: onReturn([r.required('Choose the return arrival date.'), r.dateAfterOrEqual(() => form.return_departure_date, 'Return arrival date must be on or after the return departure date.')]),
    return_arrival_time: onReturn([r.required('Choose the return arrival time.'), landsAfter('return_departure_date', 'return_arrival_date', 'return_departure_time')]),
    return_baggage_type_id: onReturn([r.required('Choose the return bag type.')]),
    ...(showPrices ? {
        fare_price: price('fare price'),
        adult_price: price('adult seat price'),
        child_price: price('child seat price'),
        infant_price: price('infant seat price'),
    } : {}),
    total_seats: [
        r.required('Enter how many seats are available.'),
        r.integer({ min: minSeats, max: 1000 }, minSeats > 1
            ? `Seats must be from ${minSeats} (already confirmed) to 1000.`
            : 'Seats must be a whole number from 1 to 1000.'),
    ],
    pnr: [r.max(30)],
});

function submit(publish = false) {
    form.publish = publish;
    if (!validate()) return;
    const options = { preserveScroll: true, onError: () => focusFirstError() };
    if (editing.value) form.put(route('admin.flights.update', props.flight.id), options);
    else form.post(route('admin.flights.store'), options);
}

const segmentClass = (active) => [
    'h-11 flex-1 rounded-xl border text-sm font-semibold transition',
    active ? 'border-secondary bg-secondary text-white shadow-sm' : 'border-slate-200 bg-white text-slate-600 hover:border-slate-300',
];
</script>

<template>
    <AdminLayout :title="title" :subtitle="isDuplicate ? 'Copied from an existing flight — set the new dates' : 'Fill in the group details agents will book'">
        <div v-if="isDuplicate" class="mx-auto mb-6 flex max-w-6xl items-center gap-3 rounded-2xl border border-tertiary-200 bg-tertiary-50 px-4 py-3 text-sm text-slate-700">
            <DocumentDuplicateIcon class="size-5 text-tertiary-700" /> Everything is copied except the dates and PNR.
        </div>

        <form class="mx-auto grid max-w-6xl gap-6 pb-24 xl:grid-cols-[1fr_320px]" novalidate @submit.prevent="submit(false)">
            <div class="space-y-6">
                <!-- Route -->
                <section class="card p-6">
                    <h2 class="flex items-center gap-2 font-semibold"><MapIcon class="size-5 text-tertiary-600" /> Route</h2>
                    <div class="mt-5 grid gap-5 sm:grid-cols-2">
                        <Select v-model="form.category_id" label="Main category" :options="options.categories" placeholder="Select category" :error="form.errors.category_id" required />
                        <Select v-model="form.sector_id" label="Sub category (sector)" :options="sectorOptions" :placeholder="form.category_id ? 'Select sector' : 'Choose a category first'" :disabled="!form.category_id" :error="form.errors.sector_id" required />
                        <Select v-model="form.airline_id" label="Airline" :options="options.airlines" placeholder="Select airline" :error="form.errors.airline_id" required class="sm:col-span-2" />
                    </div>
                </section>

                <!-- Schedule -->
                <section class="card p-6">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <h2 class="flex items-center gap-2 font-semibold"><CalendarDaysIcon class="size-5 text-tertiary-600" /> Schedule</h2>
                        <span v-if="tripDays" class="rounded-full bg-tertiary-50 px-3 py-1 text-sm font-semibold text-tertiary-800 ring-1 ring-tertiary-200">{{ tripDays }} days trip</span>
                    </div>
                    <div class="mt-5">
                        <p class="mb-1.5 flex items-center gap-1.5 text-sm font-medium text-slate-700"><ClockIcon class="size-4" /> Time format</p>
                        <div class="flex max-w-sm gap-2">
                            <button type="button" :class="segmentClass(timeFormat === '12')" :aria-pressed="timeFormat === '12'" @click="setTimeFormat('12')">12 Hour</button>
                            <button type="button" :class="segmentClass(timeFormat === '24')" :aria-pressed="timeFormat === '24'" @click="setTimeFormat('24')">24 Hour</button>
                        </div>
                        <p class="mt-1.5 text-xs text-slate-500">Choosing a format fills default times ({{ DEFAULT_TIMES.departure }} → {{ DEFAULT_TIMES.arrival }}) if they're empty. Times are always saved in 24-hour.</p>
                    </div>

                    <!-- Outbound (or the only) leg -->
                    <fieldset class="mt-6 rounded-2xl border border-slate-200 p-4 sm:p-5">
                        <legend class="flex items-center gap-2 px-1 text-sm font-semibold text-secondary">
                            <PaperAirplaneIcon class="size-4 -rotate-45" /> {{ isReturn ? 'Outbound flight (going)' : 'Flight' }}
                        </legend>
                        <div class="grid gap-5 sm:grid-cols-2">
                            <Input v-model="form.flight_code" label="Flight number" placeholder="SV801" :error="form.errors.flight_code" required class="[&_input]:uppercase" />
                            <Select v-model="form.baggage_type_id" label="Bag type" :options="options.baggageTypes" placeholder="Select bag type" :error="form.errors.baggage_type_id" required />
                            <Input v-model="form.departure_date" type="date" label="Departure date" :error="form.errors.departure_date" required />
                            <TimeInput v-model="form.departure_time" :format="timeFormat" label="Departure time" :error="form.errors.departure_time" required />
                            <Input v-model="form.arrival_date" type="date" label="Arrival date" :min="form.departure_date || undefined" :error="form.errors.arrival_date" required />
                            <TimeInput v-model="form.arrival_time" :format="timeFormat" label="Arrival time" :error="form.errors.arrival_time" required />
                            <div class="sm:col-span-2">
                                <p class="mb-1.5 text-sm font-medium text-slate-700">Meal <span class="text-rose-500">*</span></p>
                                <div class="flex max-w-sm gap-2" role="radiogroup" aria-label="Outbound meal">
                                    <button type="button" role="radio" :aria-checked="form.meal" :class="segmentClass(form.meal)" @click="form.meal = true">Yes</button>
                                    <button type="button" role="radio" :aria-checked="!form.meal" :class="segmentClass(!form.meal)" @click="form.meal = false">No</button>
                                </div>
                            </div>
                        </div>
                    </fieldset>

                    <!-- Return leg -->
                    <fieldset v-if="isReturn" class="mt-5 rounded-2xl border border-tertiary-200 bg-tertiary-50/40 p-4 sm:p-5">
                        <legend class="flex items-center gap-2 px-1 text-sm font-semibold text-secondary">
                            <PaperAirplaneIcon class="size-4 rotate-[135deg]" /> Return flight (coming back)
                        </legend>
                        <div class="grid gap-5 sm:grid-cols-2">
                            <Input v-model="form.return_flight_code" label="Flight number" placeholder="SV800" :error="form.errors.return_flight_code" required class="[&_input]:uppercase" />
                            <Select v-model="form.return_baggage_type_id" label="Bag type" :options="options.baggageTypes" placeholder="Select bag type" :error="form.errors.return_baggage_type_id" required />
                            <Input v-model="form.return_departure_date" type="date" label="Departure date" :min="form.arrival_date || undefined" :error="form.errors.return_departure_date" required />
                            <TimeInput v-model="form.return_departure_time" :format="timeFormat" label="Departure time" :error="form.errors.return_departure_time" required />
                            <Input v-model="form.return_arrival_date" type="date" label="Arrival date" :min="form.return_departure_date || undefined" :error="form.errors.return_arrival_date" required />
                            <TimeInput v-model="form.return_arrival_time" :format="timeFormat" label="Arrival time" :error="form.errors.return_arrival_time" required />
                            <div class="sm:col-span-2">
                                <p class="mb-1.5 text-sm font-medium text-slate-700">Meal <span class="text-rose-500">*</span></p>
                                <div class="flex max-w-sm gap-2" role="radiogroup" aria-label="Return meal">
                                    <button type="button" role="radio" :aria-checked="form.return_meal" :class="segmentClass(form.return_meal)" @click="form.return_meal = true">Yes</button>
                                    <button type="button" role="radio" :aria-checked="!form.return_meal" :class="segmentClass(!form.return_meal)" @click="form.return_meal = false">No</button>
                                </div>
                            </div>
                        </div>
                    </fieldset>
                    <p v-else-if="!form.sector_id" class="mt-4 text-sm text-slate-500">Choose a sector first. Return sectors also ask for the return flight.</p>
                </section>

                <!-- Pricing -->
                <section v-if="showPrices" class="card p-6">
                    <div class="flex items-center justify-between gap-3">
                        <h2 class="flex items-center gap-2 font-semibold"><BanknotesIcon class="size-5 text-tertiary-600" /> Pricing (PKR)</h2>
                        <Button size="sm" variant="ghost" :disabled="!form.fare_price" @click="copyFareToSeats">Copy fare to adult & child</Button>
                    </div>
                    <div class="mt-5 grid gap-5 sm:grid-cols-2">
                        <Input v-model="form.fare_price" type="number" min="0" step="1" label="Fare price" hint="Shown on the listing" :error="form.errors.fare_price" required class="sm:col-span-2" />
                        <Input v-model="form.adult_price" type="number" min="0" label="Adult seat price" :error="form.errors.adult_price" required />
                        <Input v-model="form.child_price" type="number" min="0" label="Child seat price" :error="form.errors.child_price" required />
                        <Input v-model="form.infant_price" type="number" min="0" label="Infant seat price" :error="form.errors.infant_price" required />
                    </div>
                </section>
                <section v-else class="card flex items-center gap-3 p-6 text-sm text-slate-500">
                    <BanknotesIcon class="size-5" /> Prices are hidden for your role and won't be changed.
                </section>

                <!-- Inventory -->
                <section class="card p-6">
                    <h2 class="flex items-center gap-2 font-semibold"><TicketIcon class="size-5 text-tertiary-600" /> Seats & PNR</h2>
                    <div class="mt-5 grid gap-5 sm:grid-cols-2">
                        <Input
                            v-model="form.total_seats" type="number" min="1" label="Quantity available" :error="form.errors.total_seats" required
                            :hint="flight?.seats_confirmed ? `${flight.seats_confirmed} seats are already confirmed.` : 'Total seats in this group.'"
                        />
                        <Input v-model="form.pnr" label="PNR" placeholder="ABC123" :error="form.errors.pnr" class="[&_input]:uppercase" hint="Agents see it only after confirmation." />
                    </div>
                </section>
            </div>

            <!-- Preview -->
            <aside class="space-y-4 xl:sticky xl:top-28 xl:self-start">
                <div class="card overflow-hidden">
                    <div class="bg-secondary px-5 py-3">
                        <p class="text-[11px] font-semibold uppercase tracking-[0.2em] text-tertiary">Agent preview</p>
                        <p class="mt-0.5 truncate font-display font-semibold !text-white">{{ selectedSector?.label ?? 'Select a sector' }}</p>
                    </div>
                    <dl class="divide-y divide-slate-100 text-sm">
                        <div class="flex justify-between px-5 py-2.5"><dt class="text-slate-500">Airline</dt><dd class="font-medium text-slate-900">{{ preview.airline?.label ?? '—' }}</dd></div>
                        <div v-for="leg in preview.legs" :key="leg.label" class="px-5 py-2.5">
                            <p class="flex items-center justify-between text-xs font-semibold uppercase tracking-wide text-slate-500">
                                <span>{{ leg.label }}</span><span class="font-display text-sm normal-case tracking-normal text-slate-900">{{ (leg.code || '—').toUpperCase() }}</span>
                            </p>
                            <p class="mt-1 text-slate-900">{{ leg.dep }} · {{ leg.depTime || '--:--' }} <span class="text-slate-400">→</span> {{ leg.arr }} · {{ leg.arrTime || '--:--' }}</p>
                            <p class="text-xs text-slate-500">Bag: {{ leg.bag ?? '—' }} · Meal <strong :class="leg.meal ? 'text-emerald-600' : 'text-rose-600'">{{ leg.meal ? 'YES' : 'NO' }}</strong></p>
                        </div>
                        <div v-if="tripDays" class="flex justify-between px-5 py-2.5"><dt class="text-slate-500">Trip</dt><dd class="font-semibold text-slate-900">{{ tripDays }} days</dd></div>
                        <div v-if="showPrices" class="flex justify-between bg-tertiary-50 px-5 py-3"><dt class="text-slate-600">Fare</dt><dd class="font-display text-lg font-bold text-secondary">{{ formatPKR(form.fare_price || null) }}</dd></div>
                        <div class="flex justify-between px-5 py-2.5"><dt class="text-slate-500">Seats</dt><dd class="font-medium text-slate-900">{{ form.total_seats || '—' }}</dd></div>
                    </dl>
                </div>
                <p v-if="flight?.status" class="px-1 text-xs text-slate-500">Current status: <strong class="text-slate-700">{{ flight.status_label }}</strong></p>
            </aside>

            <!-- Actions -->
            <div class="fixed inset-x-0 bottom-0 z-20 border-t border-slate-200 bg-white/95 backdrop-blur lg:left-72">
                <div class="mx-auto flex max-w-6xl flex-col-reverse gap-2 px-4 py-3 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                    <Button variant="ghost" :href="route('admin.flights.index')"><ArrowLeftIcon class="size-4" /> Back to flights</Button>
                    <div class="flex flex-col-reverse gap-2 sm:flex-row">
                        <template v-if="editing">
                            <Button type="submit" :loading="form.processing">Save changes</Button>
                        </template>
                        <template v-else>
                            <Button type="submit" variant="secondary" :loading="form.processing && !form.publish">Save as draft</Button>
                            <Button v-if="can('flights.publish')" variant="gold" :loading="form.processing && form.publish" @click="submit(true)">
                                <PaperAirplaneIcon class="size-4 -rotate-45" /> Save & publish
                            </Button>
                        </template>
                    </div>
                </div>
            </div>
        </form>
    </AdminLayout>
</template>

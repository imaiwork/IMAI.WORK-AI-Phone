<template>
    <view>
        <u-navbar title="自定义日期" title-bold :border-bottom="false" :background="{ background: '#ffffff' }"></u-navbar>
        <Calendar
            :key="`${maxSpan}-${maxCount}-${maxAhead}`"
            v-model="date"
            ref="calendarRef"
            multi-select
            :is-today="false"
            :default-expanded="true"
            :selected-dates="date"
            :disabled-date-method="disabledDateMethod"
            @selectDate="handleSelectDate" />
        <view class="px-4 mt-[50rpx] pb-[220rpx]">
            <view class="font-medium text-[30rpx]">已选的任务时间（{{ upcomingDateCount }}）</view>
            <view class="text-[#0000004d] text-xs mt-[4rpx] font-medium">{{ hintText }}</view>
            <view class="date-chip-list flex flex-wrap gap-2 mt-[20rpx]">
                <view
                    v-for="(item, index) in upcomingRanges"
                    :key="`soon-${item.start}-${item.end}`"
                    class="date-item"
                    :class="{ 'error-date': dateErrorIndexes.includes(index) }"
                    @click="handleDeleteDate(item.start)">
                    {{ formatRangeLabel(item.start, item.end) }}
                </view>
            </view>
        </view>
        <view class="fixed bottom-0 left-0 w-full h-[180rpx] bg-white px-6 pt-4">
            <u-button
                type="primary"
                :custom-style="{ height: '100rpx', borderRadius: '16rpx', fontWeight: 'bold' }"
                @click="handleSave"
                >确定保存</u-button
            >
        </view>
    </view>
</template>

<script setup lang="ts">
import Calendar from "@/ai_modules/device/components/calendar/calendar.vue";
import { ListenerTypeEnum } from "@/ai_modules/device/enums";
import {
    collapseDateRanges,
    formatRangeLabel,
    normalizeYmd,
    splitPastAndUpcomingDates,
    stashAutoScheduleDatesIfPending,
} from "@/ai_modules/device/hooks/useDeviceAutoSchedule";
import { useEventBusManager } from "@/hooks/useEventBusManager";

const { emit } = useEventBusManager();

const date = ref<string[]>([]);
const calendarRef = ref<InstanceType<typeof Calendar>>();
const dateErrorIndexes = ref<number[]>([]);
const maxSpan = ref(30);
const maxCount = ref(0);
const maxAhead = ref(0);
const hintText = ref("多个时间范围在30天以内");

const splitDates = computed(() => splitPastAndUpcomingDates(date.value));
const upcomingRanges = computed(() => collapseDateRanges(splitDates.value.upcoming));
const upcomingDateCount = computed(() => splitDates.value.upcoming.length);

const keepUpcomingDates = (value: unknown) => {
    const list = (Array.isArray(value) ? value : []).map((item) => normalizeYmd(item)).filter(Boolean);
    const { upcoming } = splitPastAndUpcomingDates(list);
    if (maxCount.value > 0 && upcoming.length > maxCount.value) {
        uni.$u.toast(`最多选择${maxCount.value}天`);
        return upcoming.slice(0, maxCount.value);
    }
    return upcoming;
};

const startOfDay = (value: Date) => new Date(value.getFullYear(), value.getMonth(), value.getDate()).getTime();

const disabledDateMethod = (date: Date) => {
    const today = startOfDay(new Date());
    const current = startOfDay(date);
    if (current < today) return true;
    if (maxAhead.value > 0) {
        const last = today + (maxAhead.value - 1) * 24 * 60 * 60 * 1000;
        if (current > last) return true;
    }
    return false;
};

const handleSelectDate = (value: any) => {
    date.value = keepUpcomingDates(value);
};

const handleDeleteDate = (date: string) => {
    calendarRef.value?.locateToDate(date);
};

const handleSave = () => {
    const upcoming = [...splitDates.value.upcoming].sort((a, b) => a.localeCompare(b));
    if (!upcoming.length) {
        uni.$u.toast("请选择24h自定义日期");
        return;
    }
    if (maxCount.value > 0 && upcoming.length > maxCount.value) {
        uni.$u.toast(`最多选择${maxCount.value}天`);
        return;
    }

    let maxDifference = maxSpan.value;
    let invalidIndexes = [-1, -1];

    for (let i = 0; i < upcoming.length; i++) {
        for (let j = i + 1; j < upcoming.length; j++) {
            const date1 = new Date(upcoming[i].replace(/-/g, "/"));
            const date2 = new Date(upcoming[j].replace(/-/g, "/"));
            const diffDays = Math.abs((date1.getTime() - date2.getTime()) / (24 * 60 * 60 * 1000));

            if (diffDays > maxSpan.value && diffDays > maxDifference) {
                maxDifference = diffDays;
                invalidIndexes = [i, j];
            }
        }
    }

    const isError = invalidIndexes[0] !== -1;
    dateErrorIndexes.value = invalidIndexes;

    if (isError) {
        uni.$u.toast(`不能选择时间间隔超过${maxSpan.value}天的时间`);
        return;
    }

    stashAutoScheduleDatesIfPending(upcoming);
    emit("confirm", {
        type: ListenerTypeEnum.CHOOSE_DATE,
        data: upcoming,
    });
    uni.navigateBack();
};

onLoad((options: any) => {
    if (options.date) {
        try {
            const parsed = JSON.parse(options.date);
            const { upcoming } = splitPastAndUpcomingDates(Array.isArray(parsed) ? parsed : []);
            date.value = upcoming;
        } catch {
            date.value = [];
        }
    }
    if (options.max_span) {
        maxSpan.value = Number(options.max_span) || 30;
    }
    if (options.max_count) {
        maxCount.value = Number(options.max_count) || 0;
    }
    if (options.max_ahead) {
        maxAhead.value = Number(options.max_ahead) || 0;
    }
    if (options.hint) {
        try {
            hintText.value = decodeURIComponent(String(options.hint));
        } catch {
            hintText.value = String(options.hint);
        }
    } else if (maxSpan.value !== 30 || maxCount.value > 0) {
        const parts = [`多个时间范围在${maxSpan.value}天以内`];
        if (maxCount.value > 0) parts.push(`最多选${maxCount.value}天`);
        hintText.value = parts.join("，");
    }
    if (maxAhead.value > 0) {
        hintText.value = `${hintText.value}。已过日期不占60天名额`;
    }
});
</script>

<style scoped lang="scss">
.date-chip-list {
    max-height: 280rpx;
    overflow-y: auto;
}
.date-item {
    @apply bg-[#F4F6FB] text-xs px-2 py-1 rounded-[10rpx] font-medium;
    &.error-date {
        @apply bg-[#FFE5E5];
    }
}
</style>

import type { Ref } from "vue";
import { ListenerTypeEnum } from "@/ai_modules/device/enums";
import { useEventBusManager } from "@/hooks/useEventBusManager";
import { updateDevice } from "@/api/device";

export const AUTO_SCHEDULE_DAILY = 0;
export const AUTO_SCHEDULE_CUSTOM = 1;
export const AUTO_CUSTOM_MAX_SPAN = 90;
export const AUTO_CUSTOM_MAX_COUNT = 60;
export const AUTO_CUSTOM_MAX_AHEAD = 90;

export const scheduleModeList = [
    { label: "每天跑", value: AUTO_SCHEDULE_DAILY },
    { label: "自定义", value: AUTO_SCHEDULE_CUSTOM },
];

export function toYmd(date: Date): string {
    const pad = (value: number) => String(value).padStart(2, "0");
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

/** 统一成 YYYY-MM-DD，避免 iOS 日历回写成 2026/12/15 后跟今天比大小比错。 */
export function normalizeYmd(value: unknown): string {
    const raw = String(value ?? "")
        .trim()
        .replace(/\./g, "-")
        .replace(/\//g, "-");
    const match = raw.match(/^(\d{4})-(\d{1,2})-(\d{1,2})/);
    if (!match) return "";
    const pad = (part: string) => part.padStart(2, "0");
    return `${match[1]}-${pad(match[2])}-${pad(match[3])}`;
}

export function parseAutoCustomDates(raw: unknown): string[] {
    let list: unknown[] = [];
    if (Array.isArray(raw)) {
        list = raw;
    } else if (typeof raw === "string" && raw) {
        try {
            const parsed = JSON.parse(raw);
            list = Array.isArray(parsed) ? parsed : raw.split(/[,\s]+/);
        } catch {
            list = raw.split(/[,\s]+/);
        }
    }
    const dates = new Map<string, string>();
    for (const item of list) {
        const day = normalizeYmd(item);
        if (day) dates.set(day, day);
    }
    return [...dates.keys()].sort();
}

function addDays(ymd: string, days: number): string {
    const match = ymd.match(/(\d{4})-(\d{2})-(\d{2})/);
    if (!match) return ymd;
    const date = new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]) + days);
    return toYmd(date);
}

export function collapseDateRanges(dates: string[]): Array<{ start: string; end: string }> {
    const sorted = [...new Set(dates.map((item) => normalizeYmd(item)).filter(Boolean))].sort();
    const ranges: Array<{ start: string; end: string }> = [];
    for (const day of sorted) {
        const last = ranges[ranges.length - 1];
        if (last && addDays(last.end, 1) === day) {
            last.end = day;
        } else {
            ranges.push({ start: day, end: day });
        }
    }
    return ranges;
}

export function formatDateLabel(day: string): string {
    const match = normalizeYmd(day).match(/(\d{4})-(\d{2})-(\d{2})/);
    return match ? `${Number(match[2])}月${Number(match[3])}日` : day;
}

export function formatRangeLabel(start: string, end: string): string {
    const startDay = normalizeYmd(start);
    const endDay = normalizeYmd(end);
    if (startDay === endDay) return formatDateLabel(startDay);
    const startMatch = startDay.match(/(\d{4})-(\d{2})-(\d{2})/);
    const endMatch = endDay.match(/(\d{4})-(\d{2})-(\d{2})/);
    if (startMatch && endMatch && startMatch[1] === endMatch[1] && startMatch[2] === endMatch[2]) {
        return `${Number(startMatch[2])}月${Number(startMatch[3])}日–${Number(endMatch[3])}日`;
    }
    return `${formatDateLabel(startDay)}–${formatDateLabel(endDay)}`;
}

export function splitPastAndUpcomingDates(dates: string[], today = toYmd(new Date())) {
    const past: string[] = [];
    const upcoming: string[] = [];
    const seen = new Set<string>();
    for (const item of dates) {
        const day = normalizeYmd(item);
        if (!day || seen.has(day)) continue;
        seen.add(day);
        if (day < today) past.push(day);
        else upcoming.push(day);
    }
    past.sort();
    upcoming.sort();
    return { past, upcoming, today };
}

export function formatAutoDateSummary(dates: string[]): string {
    if (!dates.length) return "未选择日期";
    const { upcoming } = splitPastAndUpcomingDates(dates);
    if (!upcoming.length) return "";
    const ranges = collapseDateRanges(upcoming);
    const labels = ranges.map((item) => formatRangeLabel(item.start, item.end));
    if (ranges.length === 1) {
        return upcoming.length === 1 ? labels[0] : `${labels[0]}，共${upcoming.length}天`;
    }
    if (ranges.length === 2) {
        return `${labels.join("、")}，共${upcoming.length}天`;
    }
    return `${labels.slice(0, 2).join("、")} 等${upcoming.length}天`;
}

export function isAutoCustomExpired(dates: string[]): boolean {
    const { upcoming } = splitPastAndUpcomingDates(dates);
    return parseAutoCustomDates(dates).length > 0 && upcoming.length === 0;
}

const PENDING_KEY = "device_auto_schedule_pending";
const DATES_KEY = "device_auto_schedule_dates";
const SAVED_KEY_PREFIX = "device_auto_schedule_saved_";

function savedScheduleKey(deviceCode: string) {
    return `${SAVED_KEY_PREFIX}${deviceCode}`;
}

function readSavedSchedule(deviceCode: string) {
    if (!deviceCode) return null;
    const saved = uni.getStorageSync(savedScheduleKey(deviceCode));
    if (!saved || typeof saved !== "object") return null;
    return saved as { auto_schedule_mode: number; auto_custom_dates?: string[] };
}

function writeSavedSchedule(
    deviceCode: string,
    payload: { auto_schedule_mode: number; auto_custom_dates?: string[] },
) {
    if (!deviceCode) return;
    uni.setStorageSync(savedScheduleKey(deviceCode), payload);
}

export function stashAutoScheduleDatesIfPending(dates: string[]) {
    const pending = uni.getStorageSync(PENDING_KEY);
    if (!pending) return;
    uni.setStorageSync(DATES_KEY, dates);
    if (pending.deviceCode) {
        writeSavedSchedule(pending.deviceCode, {
            auto_schedule_mode: AUTO_SCHEDULE_CUSTOM,
            auto_custom_dates: dates,
        });
    }
}

function takePendingAutoDates(deviceCode: string): string[] | null {
    const pending = uni.getStorageSync(PENDING_KEY);
    if (!pending || pending.deviceCode !== deviceCode) {
        return null;
    }
    const dates = uni.getStorageSync(DATES_KEY);
    uni.removeStorageSync(PENDING_KEY);
    uni.removeStorageSync(DATES_KEY);
    if (!Array.isArray(dates) || !dates.length) {
        return null;
    }
    return dates.map((item) => String(item));
}

export function openAutoCustomDatePicker(dates: string[], deviceCode: string) {
    uni.setStorageSync(PENDING_KEY, { deviceCode });
    uni.removeStorageSync(DATES_KEY);
    uni.$u.route({
        url: "/ai_modules/device/pages/custom_date/custom_date",
        params: {
            date: JSON.stringify(dates),
            max_span: String(AUTO_CUSTOM_MAX_SPAN),
            max_count: String(AUTO_CUSTOM_MAX_COUNT),
            max_ahead: String(AUTO_CUSTOM_MAX_AHEAD),
            hint: encodeURIComponent("可选今天起90天内，最多选60天"),
        },
    });
}

export function useDeviceAutoSchedule(opts: {
    deviceCode: Ref<string>;
    detail: Ref<{
        auto_type: number;
        auto_schedule_mode?: number;
        auto_custom_dates?: unknown;
    }>;
    taskSaving: Ref<boolean>;
}) {
    const { on } = useEventBusManager();
    const pendingAutoDates = ref(false);
    const lastSavedSchedule = ref<{ auto_schedule_mode: number; auto_custom_dates?: string[] } | null>(null);

    const autoDates = computed(() => parseAutoCustomDates(opts.detail.value.auto_custom_dates));
    const scheduleMode = computed(() =>
        Number(opts.detail.value.auto_schedule_mode) === AUTO_SCHEDULE_CUSTOM
            ? AUTO_SCHEDULE_CUSTOM
            : AUTO_SCHEDULE_DAILY,
    );
    const scheduleModeIndex = computed(() =>
        scheduleModeList.findIndex((item) => item.value === scheduleMode.value),
    );
    const autoDateSummary = computed(() => formatAutoDateSummary(autoDates.value));
    const autoDateExpired = computed(() => isAutoCustomExpired(autoDates.value));
    const showAutoSchedule = computed(() => Number(opts.detail.value.auto_type) === 1);

    const saveSchedule = async (payload: {
        auto_schedule_mode: number;
        auto_custom_dates?: string[];
    }) => {
        if (opts.taskSaving.value) return;
        opts.taskSaving.value = true;
        uni.showLoading({ title: "修改中...", mask: true });
        try {
            await updateDevice({
                device_code: opts.deviceCode.value,
                auto_type: 1,
                auto_schedule_mode: payload.auto_schedule_mode,
                ...(payload.auto_custom_dates ? { auto_custom_dates: payload.auto_custom_dates } : {}),
            });
            opts.detail.value.auto_type = 1;
            opts.detail.value.auto_schedule_mode = payload.auto_schedule_mode;
            if (payload.auto_custom_dates) {
                opts.detail.value.auto_custom_dates = payload.auto_custom_dates;
            }
            lastSavedSchedule.value = {
                auto_schedule_mode: payload.auto_schedule_mode,
                auto_custom_dates: payload.auto_custom_dates,
            };
            writeSavedSchedule(opts.deviceCode.value, lastSavedSchedule.value);
            uni.showToast({ title: "修改成功", icon: "none", duration: 3000 });
        } catch (error: unknown) {
            const msg = typeof error === "string" ? error : "修改失败";
            uni.showToast({ title: msg, icon: "none", duration: 3000 });
        } finally {
            uni.hideLoading();
            opts.taskSaving.value = false;
        }
    };

    const applyPickedDates = async (dates: string[]) => {
        if (!dates.length) {
            uni.showToast({ title: "请选择24h自定义日期", icon: "none", duration: 3000 });
            return false;
        }
        await saveSchedule({
            auto_schedule_mode: AUTO_SCHEDULE_CUSTOM,
            auto_custom_dates: dates,
        });
        return true;
    };

    const openAutoDates = () => {
        pendingAutoDates.value = true;
        opts.detail.value.auto_schedule_mode = AUTO_SCHEDULE_CUSTOM;
        openAutoCustomDatePicker(autoDates.value, opts.deviceCode.value);
    };

    const handleScheduleModeClick = async (index: number) => {
        if (index === scheduleModeIndex.value || opts.taskSaving.value) return;
        const mode = scheduleModeList[index]?.value;
        if (mode === AUTO_SCHEDULE_CUSTOM) {
            openAutoDates();
            return;
        }
        await saveSchedule({
            auto_schedule_mode: AUTO_SCHEDULE_DAILY,
            auto_custom_dates: autoDates.value,
        });
    };

    const consumePendingAutoDates = async () => {
        const dates = takePendingAutoDates(opts.deviceCode.value);
        if (!dates) return false;
        pendingAutoDates.value = false;
        return applyPickedDates(dates);
    };

    const flushPendingSchedule = async () => {
        await consumePendingAutoDates();
        while (opts.taskSaving.value) {
            await new Promise((resolve) => setTimeout(resolve, 50));
        }
    };

    const restoreSavedScheduleIfMissing = () => {
        const saved = lastSavedSchedule.value || readSavedSchedule(opts.deviceCode.value);
        if (!saved) return;
        lastSavedSchedule.value = saved;
        const serverMode = Number(opts.detail.value.auto_schedule_mode) || AUTO_SCHEDULE_DAILY;
        if (serverMode === Number(saved.auto_schedule_mode)) {
            if (saved.auto_custom_dates && !parseAutoCustomDates(opts.detail.value.auto_custom_dates).length) {
                opts.detail.value.auto_custom_dates = saved.auto_custom_dates;
            }
            return;
        }
        opts.detail.value.auto_schedule_mode = saved.auto_schedule_mode;
        if (saved.auto_custom_dates) {
            opts.detail.value.auto_custom_dates = saved.auto_custom_dates;
        }
    };

    on("confirm", async (res: any) => {
        if (res?.type !== ListenerTypeEnum.CHOOSE_DATE) return;
        const dates = takePendingAutoDates(opts.deviceCode.value);
        const picked = dates ?? (pendingAutoDates.value && Array.isArray(res.data)
            ? res.data.map((item: unknown) => String(item))
            : null);
        pendingAutoDates.value = false;
        if (!picked) return;
        await applyPickedDates(picked);
    });

    return {
        scheduleModeList,
        scheduleModeIndex,
        autoDateSummary,
        autoDateExpired,
        showAutoSchedule,
        handleScheduleModeClick,
        openAutoDates,
        flushPendingSchedule,
        restoreSavedScheduleIfMissing,
    };
}

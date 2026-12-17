<template>
    <popup
        ref="popupRef"
        width="860px"
        top="5vh"
        cancel-button-text=""
        confirm-button-text=""
        header-class="!p-0"
        footer-class="!p-0"
        style="padding: 0"
        :show-close="false"
        @close="close">
        <div class="bg-white rounded-2xl overflow-hidden flex flex-col h-[65vh]">
            <div class="px-6 py-4 flex items-center justify-between border-b border-slate-100 shrink-0">
                <div class="flex items-center gap-3 min-w-0">
                    <div class="w-8 h-8 rounded-lg bg-teal-50 text-teal-600 flex items-center justify-center shrink-0">
                        <Icon name="el-icon-Star" :size="18" />
                    </div>
                    <div class="min-w-0">
                        <div class="text-gray-950 text-lg font-[1000] tracking-tight">从素材库广场添加</div>
                        <div class="text-[12px] text-slate-400 font-medium mt-0.5">选进当前视频，不占上传空间</div>
                    </div>
                </div>
                <div class="flex items-center gap-3">
                    <div
                        v-if="selectedIds.length > 0"
                        class="flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-[#0065fb]/10">
                        <Icon name="el-icon-Check" color="var(--color-primary)" :size="11" />
                        <span class="text-[12px] font-black text-primary">
                            已选 {{ selectedIds.length }}
                            <template v-if="limit"> / {{ limit }}</template>
                        </span>
                    </div>
                    <div class="w-9 h-9 cursor-pointer" @click="close">
                        <close-btn />
                    </div>
                </div>
            </div>

            <div v-if="showFilters" class="px-6 py-3 border-b border-slate-50 shrink-0 space-y-3">
                <div class="flex items-center gap-2 overflow-x-auto">
                    <button
                        class="shrink-0 px-3 py-1.5 rounded-full text-xs font-bold transition-all"
                        :class="activeGroupId === 0 ? 'bg-[#E8F1FF] text-[#075ECF]' : 'bg-slate-100 text-slate-500 hover:bg-slate-200'"
                        @click="handleSwitchGroup(0)">
                        全部
                    </button>
                    <button
                        v-for="group in groups"
                        :key="group.id"
                        class="shrink-0 px-3 py-1.5 rounded-full text-xs font-bold transition-all"
                        :class="activeGroupId === group.id ? 'bg-[#E8F1FF] text-[#075ECF]' : 'bg-slate-100 text-slate-500 hover:bg-slate-200'"
                        @click="handleSwitchGroup(group.id)">
                        {{ group.name }}
                    </button>
                </div>
                <div v-if="type === 'all'" class="flex items-center gap-3">
                    <button
                        v-for="item in kindFilters"
                        :key="item.value"
                        class="text-xs font-bold transition-colors"
                        :class="activeKind === item.value ? 'text-[#075ECF]' : 'text-slate-400 hover:text-slate-600'"
                        @click="handleSwitchKind(item.value)">
                        {{ item.label }}
                    </button>
                </div>
            </div>

            <div class="grow min-h-0 py-4">
                <div v-if="loadError" class="h-full flex flex-col items-center justify-center gap-3">
                    <div class="w-16 h-16 bg-slate-50 rounded-2xl flex items-center justify-center border border-slate-100">
                        <Icon name="el-icon-WarningFilled" color="var(--slate-300)" :size="32" />
                    </div>
                    <span class="text-sm font-black text-slate-300">广场暂时打不开</span>
                </div>
                <div
                    v-else-if="!loading && !assets.length"
                    class="h-full flex flex-col items-center justify-center gap-3">
                    <div class="w-16 h-16 bg-slate-50 rounded-2xl flex items-center justify-center border border-slate-100">
                        <Icon name="el-icon-Star" color="var(--slate-300)" :size="32" />
                    </div>
                    <span class="text-sm font-black text-slate-300">{{ emptyHint }}</span>
                </div>
                <ElScrollbar v-else class="h-full" :distance="20" @end-reached="loadMore">
                    <div class="grid grid-cols-4 gap-3 px-6 pb-4">
                        <div
                            v-for="item in assets"
                            :key="item.id"
                            class="relative rounded-2xl overflow-hidden aspect-[3/4] cursor-pointer group border-2 transition-all"
                            :class="
                                isSelected(item.id)
                                    ? 'border-primary shadow-lg shadow-[#0065fb]/15 scale-[0.97]'
                                    : 'border-[transparent] hover:border-slate-200'
                            "
                            @click="toggleSelect(item)">
                            <ElImage
                                :src="item.cover_url || (item.kind === SquareKindEnum.IMAGE ? item.url : '')"
                                fit="cover"
                                lazy
                                class="w-full h-full" />
                            <div class="absolute top-2 left-2 z-10">
                                <div class="inline-flex items-center px-2 py-1 bg-[#000000]/40 backdrop-blur-sm rounded-md">
                                    <span class="text-[9px] text-white font-black tracking-wider leading-none">
                                        {{ item.kind === SquareKindEnum.VIDEO ? "视频" : "图片" }}
                                    </span>
                                </div>
                            </div>
                            <div
                                v-if="item.kind === SquareKindEnum.VIDEO && item.duration_sec"
                                class="absolute top-2 right-10 z-10">
                                <div class="inline-flex items-center px-2 py-1 bg-[#000000]/40 backdrop-blur-sm rounded-md">
                                    <span class="text-[9px] text-white font-black tracking-wider leading-none">
                                        {{ formatDuration(item.duration_sec) }}
                                    </span>
                                </div>
                            </div>
                            <div
                                v-if="isSelected(item.id)"
                                class="absolute inset-0 bg-[#0065fb]/20 flex items-start justify-end p-2">
                                <div class="w-6 h-6 rounded-full bg-primary flex items-center justify-center shadow-md">
                                    <Icon name="el-icon-Check" color="#fff" :size="12" />
                                </div>
                            </div>
                            <div
                                v-else
                                class="absolute top-2 right-2 w-6 h-6 rounded-full bg-[#000000]/20 border-2 border-white opacity-0 group-hover:opacity-100 transition-opacity" />
                            <div class="absolute bottom-0 left-0 right-0 px-2 py-1.5 bg-[#000000]/40">
                                <span class="block text-[11px] text-white font-bold truncate">{{ item.name }}</span>
                            </div>
                        </div>
                    </div>
                    <div v-if="loading || assets.length" class="py-3 text-center text-[12px] text-slate-300 font-bold">
                        {{ loading ? "加载中…" : finished ? "已加载全部" : "" }}
                    </div>
                </ElScrollbar>
            </div>

            <div
                v-if="showFooter"
                class="px-8 py-4 border-t border-slate-100 flex items-center justify-between shrink-0 bg-white">
                <span class="text-[12px] font-black text-slate-400">
                    已选 <span class="text-primary">{{ selectedIds.length }}</span> 个素材
                </span>
                <div class="flex items-center gap-3">
                    <button
                        class="px-6 h-11 rounded-xl text-sm font-black text-slate-500 hover:bg-slate-100 transition-all"
                        @click="close">
                        取消
                    </button>
                    <button
                        class="px-10 h-11 rounded-xl bg-primary text-white text-sm font-[1000] shadow-lg shadow-[#0065fb]/20 hover:bg-[#0056d6] hover:scale-[1.02] active:scale-95 transition-all disabled:opacity-40 disabled:cursor-not-allowed disabled:scale-100"
                        :disabled="!selectedIds.length"
                        @click="confirm">
                        添加到素材
                        <span v-if="selectedIds.length" class="opacity-70 text-xs ml-1">({{ selectedIds.length }})</span>
                    </button>
                </div>
            </div>
        </div>
    </popup>
</template>

<script setup lang="ts">
import { getSquareBrowse } from "@/api/square";
import { SquareKindEnum, mapSquareAssets } from "@/pages/app/digital_human/_enums/square";

const props = withDefaults(
    defineProps<{
        type?: "all" | "image" | "video";
        limit?: number;
    }>(),
    {
        type: "all",
        limit: 9,
    },
);

const emit = defineEmits<{
    (e: "select", value: ReturnType<typeof mapSquareAssets>): void;
    (e: "close"): void;
}>();

const popupRef = shallowRef();
const PAGE_SIZE = 20;

const groups = ref<any[]>([]);
const assets = ref<any[]>([]);
const loadError = ref(false);
const loading = ref(false);
const finished = ref(false);
const pageNo = ref(1);
const activeGroupId = ref(0);
const activeKind = ref(0);
const selectedIds = ref<number[]>([]);
let requestSeq = 0;

const kindFilters = [
    { label: "全部", value: 0 },
    { label: "视频", value: SquareKindEnum.VIDEO },
    { label: "图片", value: SquareKindEnum.IMAGE },
];

const lockedKind = computed(() => {
    if (props.type === "video") return SquareKindEnum.VIDEO;
    if (props.type === "image") return SquareKindEnum.IMAGE;
    return 0;
});

const queryKind = computed(() => lockedKind.value || activeKind.value);

const isPlazaUnconfigured = computed(
    () =>
        !loading.value &&
        !loadError.value &&
        !groups.value.length &&
        !assets.value.length &&
        activeGroupId.value === 0 &&
        queryKind.value === 0,
);

const showFilters = computed(() => !loadError.value && groups.value.length > 0);
const showFooter = computed(
    () => !loadError.value && !isPlazaUnconfigured.value && (loading.value || assets.value.length > 0),
);

const emptyHint = computed(() => {
    if (isPlazaUnconfigured.value) return "站长还没有配置广场素材，配置上架后可直接选进当前视频";
    if (queryKind.value || activeGroupId.value) return "这一组还没有上架素材";
    return "广场还没有上架素材";
});

const isSelected = (id: number) => selectedIds.value.includes(id);

const formatDuration = (sec: number) => {
    const n = Number(sec) || 0;
    if (n <= 0) return "";
    const m = Math.floor(n / 60);
    const s = Math.floor(n % 60);
    return m > 0 ? `${m}:${String(s).padStart(2, "0")}` : `${s}s`;
};

const toggleSelect = (item: any) => {
    if (isSelected(item.id)) {
        selectedIds.value = selectedIds.value.filter((id) => id !== item.id);
        return;
    }
    if (props.limit && selectedIds.value.length >= props.limit) {
        feedback.msgWarning(`最多选择 ${props.limit} 个素材`);
        return;
    }
    selectedIds.value = selectedIds.value.concat(item.id);
};

const loadPage = async (reset: boolean) => {
    if (!reset && (loading.value || finished.value)) return;
    const reqId = ++requestSeq;
    const nextPage = reset ? 1 : pageNo.value + 1;
    if (reset) {
        finished.value = false;
        assets.value = [];
    }
    loading.value = true;
    loadError.value = false;
    try {
        const res: any = await getSquareBrowse({
            page_no: nextPage,
            page_size: PAGE_SIZE,
            ...(activeGroupId.value ? { group_id: activeGroupId.value } : {}),
            ...(queryKind.value ? { kind: queryKind.value } : {}),
        });
        if (reqId !== requestSeq) return;
        groups.value = res?.groups || [];
        const rows = res?.lists || res?.assets || [];
        assets.value = reset ? rows : assets.value.concat(rows);
        pageNo.value = nextPage;
        const count = Number(res?.count || 0);
        finished.value = assets.value.length >= count || rows.length < PAGE_SIZE;
    } catch {
        if (reqId !== requestSeq) return;
        loadError.value = reset;
        if (reset) {
            groups.value = [];
            assets.value = [];
        }
    } finally {
        if (reqId === requestSeq) loading.value = false;
    }
};

const loadMore = () => loadPage(false);

const handleSwitchGroup = (id: number) => {
    if (activeGroupId.value === id) return;
    activeGroupId.value = id;
    loadPage(true);
};

const handleSwitchKind = (kind: number) => {
    if (activeKind.value === kind) return;
    activeKind.value = kind;
    loadPage(true);
};

const confirm = () => {
    if (!selectedIds.value.length) return;
    const selected = assets.value.filter((item) => selectedIds.value.includes(item.id));
    const mapped = mapSquareAssets(selected);
    if (!mapped.length) {
        feedback.msgWarning("没有可用的广场素材");
        return;
    }
    emit("select", mapped);
    close();
};

const open = () => {
    selectedIds.value = [];
    activeGroupId.value = 0;
    activeKind.value = lockedKind.value;
    popupRef.value?.open();
    loadPage(true);
};

const close = () => {
    emit("close");
};

defineExpose({ open, close });
</script>

<template>
    <view v-if="embedded" class="mat-group-list">
        <view class="mat-group-create active:opacity-70" @click="openNamePopup()">
            <u-icon name="plus" color="#0761D9" size="28"></u-icon>
            <text>新建分组</text>
        </view>
        <view v-if="loading" class="py-[24rpx] text-center text-[24rpx] text-[#94A3B8]">加载中…</view>
        <view v-for="group in groups" :key="group.id" class="mat-group-row active:opacity-70" @click="emit('select', group.id, group.name)">
            <view class="min-w-0 flex-1">
                <text class="mat-group-name line-clamp-1">{{ group.name }}</text>
                <text class="mat-group-count">{{ group.copy_count }} 条文案</text>
            </view>
            <view class="mat-group-manage active:opacity-70" @click.stop="manageGroup(group)">
                <text>管理</text>
            </view>
        </view>
        <view class="mat-group-row active:opacity-70" @click="emit('select', 0, '未分组')">
            <view class="min-w-0 flex-1">
                <text class="mat-group-name">未分组</text>
                <text class="mat-group-count">{{ ungroupedCount }} 条文案</text>
            </view>
        </view>
    </view>
    <popup-bottom
        v-else
        v-model="show"
        height="72%"
        border-radius="48"
        custom-class="bg-white"
        :z-index="5004"
        :clearable="false"
        :mask-close-able="true"
        @input="emit('update:modelValue', $event)">
        <template #header>
            <view class="copy-handle"></view>
            <view class="copy-header">
                <view class="flex-1 min-w-0">
                    <text class="text-[34rpx] font-semibold text-[#202937]">文案分组</text>
                    <text class="block mt-[8rpx] text-[24rpx] text-[#647184] leading-[36rpx]">
                        只给当前的「{{ typeLabel }}」用。新闻体、口播文案、素材混剪的分组互不影响。
                    </text>
                </view>
                <view class="copy-close active:opacity-70" @click="emit('update:modelValue', false)">
                    <u-icon name="close" color="#5B6B80" size="24"></u-icon>
                </view>
            </view>
        </template>
        <template #content>
            <view class="copy-pop">
                <view class="copy-scroll-wrap">
                    <scroll-view scroll-y class="h-full">
                        <view v-if="loading" class="py-[40rpx] text-center text-[24rpx] text-[#94A3B8]">加载中…</view>
                        <view class="mat-group-list">
                            <view class="mat-group-create active:opacity-70" @click="openNamePopup()">
                                <u-icon name="plus" color="#0761D9" size="28"></u-icon>
                                <text>新建分组</text>
                            </view>
                            <view v-for="group in groups" :key="group.id" class="mat-group-row">
                                <view class="min-w-0 flex-1">
                                    <text class="mat-group-name line-clamp-1">{{ group.name }}</text>
                                    <text class="mat-group-count">{{ group.copy_count }} 条文案</text>
                                </view>
                                <view class="mat-group-manage active:opacity-70" @click="manageGroup(group)">
                                    <text>管理</text>
                                </view>
                            </view>
                        </view>
                    </scroll-view>
                </view>
            </view>
        </template>
    </popup-bottom>
    <u-popup v-model="showNamePopup" mode="center" width="86%" border-radius="24" :z-index="5010">
        <view class="mat-name-popup">
            <text class="mat-name-title">{{ editingGroupId ? "修改名称" : "新建分组" }}</text>
            <input
                v-model="draftName"
                class="mat-name-input"
                maxlength="30"
                placeholder="分组名称，最多 30 个字"
                confirm-type="done"
                @confirm="submitName" />
            <view class="mat-name-actions">
                <view class="mat-name-btn" @click="showNamePopup = false">取消</view>
                <view class="mat-name-btn mat-name-btn--on" @click="submitName">确定</view>
            </view>
        </view>
    </u-popup>
</template>

<script setup lang="ts">
import { computed, ref, watch } from "vue";
import {
    addCopywritingGroup,
    deleteCopywritingGroup,
    getCopywritingGroupList,
    updateCopywritingGroup,
} from "@/api/person";

interface CopyGroupItem {
    id: number;
    name: string;
    copy_count: number;
}

const DRIVER_LABELS: Record<number, string> = {
    1: "新闻体",
    2: "口播文案",
    3: "素材混剪口播",
};

const props = defineProps<{
    modelValue: boolean;
    personaId: string | number;
    driverType: number;
    embedded?: boolean;
    ungroupedCount?: number;
}>();

const emit = defineEmits<{
    (event: "update:modelValue", value: boolean): void;
    (event: "changed"): void;
    (event: "select", id: number, name: string): void;
    (event: "moveIn"): void;
}>();

const show = computed({
    get: () => props.modelValue,
    set: (value: boolean) => emit("update:modelValue", value),
});

const typeLabel = computed(() => DRIVER_LABELS[Number(props.driverType)] || "当前文案");

const groups = ref<CopyGroupItem[]>([]);
const loading = ref(false);
const draftName = ref("");
const showNamePopup = ref(false);
const editingGroupId = ref(0);

const loadGroups = async (): Promise<void> => {
    if (!props.personaId) {
        groups.value = [];
        return;
    }
    loading.value = true;
    try {
        const res: any = await getCopywritingGroupList({
            persona_id: props.personaId,
            driver_type: props.driverType,
            page_no: 1,
            page_size: 100,
        });
        const list = Array.isArray(res?.lists) ? res.lists : [];
        groups.value = list.map((item: any) => ({
            id: Number(item.id) || 0,
            name: String(item.name || ""),
            copy_count: Number(item.copy_count) || 0,
        }));
    } catch (error: any) {
        groups.value = [];
        uni.$u.toast(error || "文案分组加载失败");
    } finally {
        loading.value = false;
    }
};

watch(
    () => [props.modelValue, props.driverType, props.embedded] as const,
    ([visible]) => {
        if (!visible && !props.embedded) return;
        draftName.value = "";
        loadGroups();
    },
    { immediate: true },
);

const openNamePopup = (group?: CopyGroupItem): void => {
    editingGroupId.value = group?.id || 0;
    draftName.value = group?.name || "";
    showNamePopup.value = true;
};

const submitName = async (): Promise<void> => {
    const name = draftName.value.trim();
    if (!name) {
        uni.$u.toast("请填写分组名称");
        return;
    }
    const editing = groups.value.find((item) => item.id === editingGroupId.value);
    if (editing && name === editing.name) {
        showNamePopup.value = false;
        return;
    }
    try {
        if (editingGroupId.value) {
            await updateCopywritingGroup({ id: editingGroupId.value, name });
            uni.$u.toast("分组名称已更新");
        } else {
            await addCopywritingGroup({ persona_id: props.personaId, driver_type: props.driverType, name });
            uni.$u.toast("已新建分组");
        }
        showNamePopup.value = false;
        await loadGroups();
        emit("changed");
    } catch (error: any) {
        uni.$u.toast(error || (editingGroupId.value ? "修改失败" : "新建失败"));
    }
};

const manageGroup = (group: CopyGroupItem): void => {
    uni.showActionSheet({
        itemList: ["修改名称", "批量移入文案", "删除分组"],
        success: ({ tapIndex }) => {
            if (tapIndex === 0) {
                openNamePopup(group);
                return;
            }
            if (tapIndex === 1) {
                emit("moveIn");
                return;
            }
            uni.showModal({
                title: "删除分组",
                content: "分组里的文案会回到未分组。",
                confirmColor: "#F56C6C",
                cancelText: "取消",
                confirmText: "删除",
                success: async ({ confirm }) => {
                    if (!confirm) return;
                    try {
                        await deleteCopywritingGroup({ id: group.id });
                        uni.$u.toast("分组已删除");
                        await loadGroups();
                        emit("changed");
                    } catch (error: any) {
                        uni.$u.toast(error || "删除失败");
                    }
                },
            });
        },
    });
};
</script>

<style lang="scss" scoped>
.copy-handle {
    @apply w-[64rpx] h-[8rpx] rounded-[8rpx] bg-[#DCE3EC] mx-auto mt-[20rpx] mb-[4rpx];
}
.copy-header {
    @apply flex items-center gap-[24rpx] px-[36rpx] pt-[18rpx] pb-[26rpx]
        border-[0] border-b-[2rpx] border-solid border-[#EEF1F5];
}
.copy-close {
    @apply relative w-[56rpx] h-[56rpx] rounded-full bg-[#F1F4F8] flex items-center justify-center shrink-0;
}
.copy-pop {
    @apply h-full flex flex-col;
}
.copy-scroll-wrap {
    @apply grow min-h-0 px-[36rpx] pt-[24rpx] pb-[28rpx];
}
.mat-group-list {
    @apply flex flex-col gap-[16rpx];
}
.mat-group-create {
    @apply min-h-[88rpx] px-[24rpx] rounded-[20rpx] flex items-center justify-center gap-[8rpx] text-[26rpx] text-[#0761D9] bg-[#E8F1FF];
}
.mat-group-row {
    @apply min-h-[108rpx] px-[24rpx] py-[18rpx] rounded-[20rpx] flex items-center gap-[16rpx] bg-white border-[2rpx] border-solid border-[#E1E7EF];
}
.mat-group-name {
    @apply block text-[28rpx] text-[#26364E];
}
.mat-group-count {
    @apply block mt-[6rpx] text-[22rpx] text-[#748297];
}
.mat-group-manage {
    @apply shrink-0 px-[22rpx] py-[10rpx] rounded-full text-[24rpx] text-[#0761D9] bg-[#E8F1FF];
}
.mat-name-popup {
    @apply px-[32rpx] pt-[36rpx] pb-[28rpx];
}
.mat-name-title {
    @apply block text-center text-[30rpx] font-[650] text-[#26364E];
}
.mat-name-input {
    @apply mt-[28rpx] h-[80rpx] px-[20rpx] rounded-[16rpx] bg-[#F4F6FA] text-[28rpx];
}
.mat-name-actions {
    @apply mt-[28rpx] flex gap-[16rpx];
}
.mat-name-btn {
    @apply flex-1 h-[80rpx] rounded-full flex items-center justify-center text-[28rpx] text-[#607087] bg-[#F4F6FA];
}
.mat-name-btn--on {
    @apply text-white bg-[#0761D9];
}
</style>

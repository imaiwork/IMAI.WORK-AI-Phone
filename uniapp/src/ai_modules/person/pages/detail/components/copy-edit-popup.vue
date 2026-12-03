<template>
    <popup-bottom
        v-model="show"
        :height="isPublish ? '72%' : '92%'"
        border-radius="48"
        custom-class="bg-white"
        :z-index="5002"
        :clearable="false"
        :mask-close-able="true"
        @input="emit('update:modelValue', $event)">
        <template #header>
            <view class="copy-handle"></view>
            <view class="copy-header">
                <view class="flex-1 min-w-0">
                    <text class="text-[34rpx] font-semibold text-[#202937]">{{ popupTitle }}</text>
                    <text class="block mt-[8rpx] text-[24rpx] text-[#647184] leading-[36rpx]">
                        {{ copyTypeLabel }} · {{ fieldHint }}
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
                        <view class="copy-field">
                            <view class="copy-label-row">
                                <text class="copy-label">{{ isNews ? "标题内容" : "标题" }}</text>
                                <text class="copy-count">{{ localForm.title.length }}/{{ limits.title }}</text>
                            </view>
                            <view v-if="isNews" class="copy-textarea-wrap">
                                <textarea
                                    v-model="localForm.title"
                                    :maxlength="limits.title"
                                    class="copy-textarea"
                                    placeholder="请输入标题"
                                    placeholder-style="color: #647184" />
                            </view>
                            <view v-else class="copy-input-wrap">
                                <input
                                    v-model="localForm.title"
                                    :maxlength="limits.title"
                                    class="copy-input"
                                    placeholder="请输入标题"
                                    placeholder-style="color: #647184"
                                    confirm-type="done" />
                            </view>
                        </view>

                        <view v-if="!isNews" class="copy-field">
                            <view class="copy-label-row">
                                <text class="copy-label">正文</text>
                                <text class="copy-count">{{ localForm.content.length }}/{{ limits.content }}</text>
                            </view>
                            <view class="copy-textarea-wrap">
                                <textarea
                                    v-model="localForm.content"
                                    :maxlength="limits.content"
                                    class="copy-textarea"
                                    placeholder="请输入内容"
                                    placeholder-style="color: #647184" />
                            </view>
                        </view>

                        <view v-if="isPublish" class="copy-field">
                            <view class="copy-label-row">
                                <text class="copy-label">话题</text>
                                <text class="copy-count">{{ localForm.topic.length }}/{{ limits.topic }}</text>
                            </view>
                            <view class="copy-input-wrap">
                                <input
                                    v-model="localForm.topic"
                                    :maxlength="limits.topic"
                                    class="copy-input"
                                    placeholder="输入话题，多个话题用空格分隔"
                                    placeholder-style="color: #647184"
                                    confirm-type="done" />
                            </view>
                        </view>

                        <template v-if="!isPublish">
                            <view class="copy-field">
                                <view class="copy-label-row">
                                    <text class="copy-label">发布标题</text>
                                    <text class="copy-count">{{ localForm.publish_title.length }}/{{ pairLimits.title }}</text>
                                </view>
                                <view class="copy-input-wrap">
                                    <input
                                        v-model="localForm.publish_title"
                                        :maxlength="pairLimits.title"
                                        class="copy-input"
                                        placeholder="可以不填"
                                        placeholder-style="color: #647184"
                                        confirm-type="done" />
                                </view>
                            </view>
                            <view class="copy-field">
                                <view class="copy-label-row">
                                    <text class="copy-label">发布正文</text>
                                    <text class="copy-count">{{ localForm.publish_content.length }}/{{ pairLimits.content }}</text>
                                </view>
                                <view class="copy-textarea-wrap">
                                    <textarea
                                        v-model="localForm.publish_content"
                                        :maxlength="pairLimits.content"
                                        class="copy-textarea"
                                        placeholder="可以不填"
                                        placeholder-style="color: #647184" />
                                </view>
                            </view>
                            <view class="copy-field">
                                <view class="copy-label-row">
                                    <text class="copy-label">话题</text>
                                    <text class="copy-count">{{ localForm.publish_topic.length }}/{{ pairLimits.topic }}</text>
                                </view>
                                <view class="copy-input-wrap">
                                    <input
                                        v-model="localForm.publish_topic"
                                        :maxlength="pairLimits.topic"
                                        class="copy-input"
                                        placeholder="可以不填，多个话题用空格分隔"
                                        placeholder-style="color: #647184"
                                        confirm-type="done" />
                                </view>
                            </view>
                        </template>

                        <view v-if="!isPublish" class="copy-field">
                            <view class="copy-label-row">
                                <text class="copy-label">背景音乐分组</text>
                            </view>
                            <view class="copy-select" @click="showMusicGroups = !showMusicGroups">
                                <text class="flex-1 min-w-0">{{ selectedMusicGroupLabel }}</text>
                                <u-icon
                                    :name="showMusicGroups ? 'arrow-up' : 'arrow-down'"
                                    color="#647184"
                                    size="24"></u-icon>
                            </view>
                            <view v-if="showMusicGroups" class="copy-options">
                                <view
                                    class="copy-option"
                                    :class="{ 'copy-option--on': !localForm.music_group_id }"
                                    @click="handlePickMusicGroup(0)">
                                    <text class="flex-1 min-w-0">不绑定（系统随机）</text>
                                    <u-icon
                                        v-if="!localForm.music_group_id"
                                        name="checkmark"
                                        color="#0065FB"
                                        size="26"></u-icon>
                                </view>
                                <view
                                    v-for="group in musicGroups"
                                    :key="group.id"
                                    class="copy-option"
                                    :class="{ 'copy-option--on': localForm.music_group_id === group.id }"
                                    @click="handlePickMusicGroup(group.id)">
                                    <text class="flex-1 min-w-0">{{ group.name }}</text>
                                    <text v-if="!group.music_count" class="copy-option-tip">暂无曲目</text>
                                    <u-icon
                                        v-else-if="localForm.music_group_id === group.id"
                                        name="checkmark"
                                        color="#0065FB"
                                        size="26"></u-icon>
                                </view>
                            </view>
                            <text class="copy-hint">
                                人设合成规则里已选音乐分组时以人设为准，未选时才用这里的背景音乐。
                            </text>
                        </view>

                        <view v-if="!isPublish" class="copy-field">
                            <view class="copy-label-row">
                                <text class="copy-label">素材分组</text>
                            </view>
                            <view class="copy-select" @click="showMaterialGroups = !showMaterialGroups">
                                <text class="flex-1 min-w-0 truncate">{{ selectedMaterialGroupLabel }}</text>
                                <u-icon
                                    :name="showMaterialGroups ? 'arrow-up' : 'arrow-down'"
                                    color="#647184"
                                    size="24"></u-icon>
                            </view>
                            <view v-if="showMaterialGroups" class="copy-options">
                                <view
                                    class="copy-option"
                                    :class="{ 'copy-option--on': !localForm.material_group_ids.length }"
                                    @click="handlePickMaterialGroup(0)">
                                    <text class="flex-1 min-w-0">不绑定</text>
                                    <u-icon
                                        v-if="!localForm.material_group_ids.length"
                                        name="checkmark"
                                        color="#0065FB"
                                        size="26"></u-icon>
                                </view>
                                <view
                                    v-for="group in materialGroups"
                                    :key="group.id"
                                    class="copy-option"
                                    :class="{ 'copy-option--on': localForm.material_group_ids.includes(group.id) }"
                                    @click="handlePickMaterialGroup(group.id)">
                                    <text class="flex-1 min-w-0">{{ group.name }}</text>
                                    <u-icon
                                        v-if="localForm.material_group_ids.includes(group.id)"
                                        name="checkmark"
                                        color="#0065FB"
                                        size="26"></u-icon>
                                </view>
                            </view>
                            <text v-if="foreignMaterialName" class="copy-hint">
                                这条文案绑过「{{ foreignMaterialName }}」，属于另一种素材模式。现在是{{ currentMaterialModeLabel }}，合成按当前模式取素材，这一条不会因此失败，也不会用那一组。保存后这个绑定会清掉；先关掉、再切回原来的模式，绑定还在。
                            </text>
                            <text v-else class="copy-hint">
                                视频剪辑里该类型已指定素材分组时以那里为准，未指定时才用这里勾选的分组，可以多选。
                            </text>
                        </view>

                        <view v-if="!isPublish" class="copy-field">
                            <view class="copy-label-row">
                                <text class="copy-label">文案分组</text>
                            </view>
                            <view class="copy-select" @click="showCopyGroups = !showCopyGroups">
                                <text class="flex-1 min-w-0">{{ selectedCopyGroupLabel }}</text>
                                <u-icon
                                    :name="showCopyGroups ? 'arrow-up' : 'arrow-down'"
                                    color="#647184"
                                    size="24"></u-icon>
                            </view>
                            <view v-if="showCopyGroups" class="copy-options">
                                <view
                                    class="copy-option"
                                    :class="{ 'copy-option--on': !localForm.copy_group_id }"
                                    @click="handlePickCopyGroup(0)">
                                    <text class="flex-1 min-w-0">不归组</text>
                                    <u-icon
                                        v-if="!localForm.copy_group_id"
                                        name="checkmark"
                                        color="#0065FB"
                                        size="26"></u-icon>
                                </view>
                                <view
                                    v-for="group in copyGroups"
                                    :key="group.id"
                                    class="copy-option"
                                    :class="{ 'copy-option--on': localForm.copy_group_id === group.id }"
                                    @click="handlePickCopyGroup(group.id)">
                                    <text class="flex-1 min-w-0">{{ group.name }}</text>
                                    <u-icon
                                        v-if="localForm.copy_group_id === group.id"
                                        name="checkmark"
                                        color="#0065FB"
                                        size="26"></u-icon>
                                </view>
                            </view>
                            <text class="copy-hint">
                                合成规则指定了文案分组时，只用那一组。不指定时，归组和不归组的文案都会用到。
                            </text>
                        </view>
                    </scroll-view>
                </view>
                <view class="copy-footer">
                    <button class="plain-btn copy-save" @click="handleConfirm">保存文案</button>
                </view>
            </view>
        </template>
    </popup-bottom>
</template>

<script setup lang="ts">
import { computed, reactive, ref, watch } from "vue";
import { getSystemMusicGroups } from "@/api/digital_human";
import { getCopywritingGroupList, getMaterialGroupList } from "@/api/person";
import { MaterialUseModeApiEnum } from "@/ai_modules/person/enums";
import {
    COPY_PUBLISH_CONTENT_LIMIT,
    COPY_TITLE_LIMIT,
    COPY_TOPIC_LIMIT,
    copyDriveTypes,
    getCopyLimits,
    isNewsCopy,
    isPublishCopy,
    type CopyFormData,
} from "../hooks/useCopyLibrary";

interface MusicGroupOption {
    id: number;
    name: string;
    music_count: number;
}

const props = defineProps<{
    modelValue: boolean;
    form: CopyFormData | null;
    libraryType: number;
    driverType: number;
    personaId?: string | number;
    materialUseMode?: number;
}>();

const emit = defineEmits<{
    (event: "update:modelValue", value: boolean): void;
    (event: "confirm", value: CopyFormData): void;
}>();

const localForm = reactive<CopyFormData>({
    id: undefined,
    title: "",
    content: "",
    topic: "",
    publish_title: "",
    publish_content: "",
    publish_topic: "",
    music_group_id: 0,
    material_group_id: 0,
    material_group_ids: [] as number[],
    copy_group_id: 0,
});

const show = computed({
    get: () => props.modelValue,
    set: (value: boolean) => emit("update:modelValue", value),
});

const isNews = computed(() => isNewsCopy(props.libraryType, props.driverType));
const isPublish = computed(() => isPublishCopy(props.libraryType));
const limits = computed(() => getCopyLimits(props.libraryType, props.driverType));
const copyTypeLabel = computed(() =>
    isPublish.value
        ? "发布文案"
        : copyDriveTypes.find((item) => item.key === props.driverType)?.label || "视频驱动文案",
);

const popupTitle = computed(() => (localForm.id ? "编辑文案" : "新增文案"));
const pairLimits = { title: COPY_TITLE_LIMIT, content: COPY_PUBLISH_CONTENT_LIMIT, topic: COPY_TOPIC_LIMIT };
const fieldHint = computed(() => {
    if (isPublish.value) return "至少填写一项内容";
    return isNews.value ? "标题内容必填，发布文案可以不填" : "至少填写一项内容，发布文案可以不填";
});

const musicGroups = ref<MusicGroupOption[]>([]);
const showMusicGroups = ref(false);
const materialGroups = ref<{ id: number; name: string }[]>([]);
const copyGroups = ref<{ id: number; name: string }[]>([]);
const showMaterialGroups = ref(false);
const showCopyGroups = ref(false);
const openedMaterialItems = ref<{ id: number; name: string }[]>([]);
const materialGroupTouched = ref(false);
const materialGroupsLoaded = ref(false);

// 全部分组（含暂无曲目的空分组）：空分组也允许绑定，等曲目补进来自然生效
const queryMusicGroups = async (): Promise<void> => {
    let loaded = false;
    try {
        const res: any = await getSystemMusicGroups({ all: 1 });
        const list = Array.isArray(res) ? res : res?.list || [];
        musicGroups.value = list.map((group: any) => ({
            id: Number(group.id) || 0,
            name: String(group.name || ""),
            music_count: Number(group.music_count) || 0,
        }));
        loaded = true;
    } catch {
        musicGroups.value = [];
    }
    // 绑定过的分组被删掉时回到「不绑定」，避免把脏 id 又提交回去；
    // 接口失败不算「分组被删」，保持原绑定不动
    if (
        loaded &&
        localForm.music_group_id > 0 &&
        !musicGroups.value.some((group) => group.id === localForm.music_group_id)
    ) {
        localForm.music_group_id = 0;
    }
};

const selectedMusicGroupLabel = computed(() => {
    if (!localForm.music_group_id) return "不绑定（系统随机）";
    const hit = musicGroups.value.find((group) => group.id === localForm.music_group_id);
    return hit ? hit.name : "不绑定（系统随机）";
});

const handlePickMusicGroup = (groupId: number): void => {
    localForm.music_group_id = Math.max(0, Number(groupId) || 0);
    showMusicGroups.value = false;
};

const queryBoundGroups = async (): Promise<void> => {
    const personaId = props.personaId;
    if (!personaId) {
        materialGroups.value = [];
        copyGroups.value = [];
        return;
    }
    const keepOriginal = Number(props.materialUseMode) === MaterialUseModeApiEnum.ORIGINAL ? 1 : 0;
    let materialLoaded = false;
    let copyLoaded = false;
    try {
        const res: any = await getMaterialGroupList({
            persona_id: personaId,
            keep_original: keepOriginal,
            page_no: 1,
            page_size: 100,
        });
        const list = Array.isArray(res?.lists) ? res.lists : [];
        materialGroups.value = list.map((group: any) => ({
            id: Number(group.id) || 0,
            name: String(group.name || ""),
        }));
        materialLoaded = true;
    } catch {
        materialGroups.value = [];
    }
    materialGroupsLoaded.value = materialLoaded;
    try {
        const res: any = await getCopywritingGroupList({
            persona_id: personaId,
            driver_type: props.driverType,
            page_no: 1,
            page_size: 100,
        });
        const list = Array.isArray(res?.lists) ? res.lists : [];
        copyGroups.value = list.map((group: any) => ({
            id: Number(group.id) || 0,
            name: String(group.name || ""),
        }));
        copyLoaded = true;
    } catch {
        copyGroups.value = [];
    }
    if (materialLoaded && !materialGroupTouched.value) {
        const openedIds = openedMaterialItems.value.map((item) => item.id);
        localForm.material_group_ids = openedIds.filter((id) =>
            materialGroups.value.some((group) => group.id === id),
        );
    } else if (materialLoaded) {
        localForm.material_group_ids = localForm.material_group_ids.filter((id) =>
            materialGroups.value.some((group) => group.id === id),
        );
    }
    if (
        copyLoaded &&
        localForm.copy_group_id > 0 &&
        !copyGroups.value.some((group) => group.id === localForm.copy_group_id)
    ) {
        localForm.copy_group_id = 0;
    }
};

const selectedMaterialGroupLabel = computed(() => {
    const names = localForm.material_group_ids
        .map((id) => materialGroups.value.find((group) => group.id === id)?.name || "")
        .filter((name) => name !== "");
    return names.length ? names.join("、") : "不绑定";
});

const currentMaterialModeLabel = computed(() =>
    Number(props.materialUseMode) === MaterialUseModeApiEnum.ORIGINAL ? "原图" : "自动适配",
);

const foreignMaterialName = computed(() => {
    if (!materialGroupsLoaded.value) return "";
    const missing = openedMaterialItems.value.filter(
        (item) => item.id > 0 && !materialGroups.value.some((group) => group.id === item.id),
    );
    if (!missing.length) return "";
    return missing.map((item) => item.name).filter((name) => name !== "").join("、") || "原分组";
});

const selectedCopyGroupLabel = computed(() => {
    if (!localForm.copy_group_id) return "不归组";
    const hit = copyGroups.value.find((group) => group.id === localForm.copy_group_id);
    return hit ? hit.name : "不归组";
});

const handlePickMaterialGroup = (groupId: number): void => {
    materialGroupTouched.value = true;
    const id = Math.max(0, Number(groupId) || 0);
    if (id <= 0) {
        localForm.material_group_ids = [];
        return;
    }
    const ids = localForm.material_group_ids.slice();
    const index = ids.indexOf(id);
    if (index >= 0) {
        ids.splice(index, 1);
    } else {
        ids.push(id);
    }
    localForm.material_group_ids = ids;
};

const handlePickCopyGroup = (groupId: number): void => {
    localForm.copy_group_id = Math.max(0, Number(groupId) || 0);
    showCopyGroups.value = false;
};

watch(
    () => props.modelValue,
    (visible) => {
        showMusicGroups.value = false;
        showMaterialGroups.value = false;
        showCopyGroups.value = false;
        if (!visible) return;
        localForm.id = props.form?.id;
        localForm.title = props.form?.title ?? "";
        localForm.content = props.form?.content ?? "";
        localForm.topic = props.form?.topic ?? "";
        localForm.publish_title = props.form?.publish_title ?? "";
        localForm.publish_content = props.form?.publish_content ?? "";
        localForm.publish_topic = props.form?.publish_topic ?? "";
        localForm.music_group_id = Number(props.form?.music_group_id) || 0;
        localForm.material_group_ids = Array.isArray(props.form?.material_group_ids)
            ? props.form.material_group_ids.map((id) => Number(id) || 0).filter((id) => id > 0)
            : [];
        localForm.material_group_id = localForm.material_group_ids[0] || 0;
        localForm.copy_group_id = Number(props.form?.copy_group_id) || 0;
        const opened = Array.isArray(props.form?.material_group_items) ? props.form.material_group_items : [];
        openedMaterialItems.value = opened.length
            ? opened
                  .map((item) => ({ id: Number(item.id) || 0, name: String(item.name || "") }))
                  .filter((item) => item.id > 0)
            : localForm.material_group_ids.map((id) => ({ id, name: "" }));
        materialGroupTouched.value = false;
        if (!isPublish.value) {
            queryMusicGroups();
            queryBoundGroups();
        }
    },
    { immediate: true },
);

watch(
    () => props.materialUseMode,
    () => {
        if (!props.modelValue || isPublish.value) return;
        queryBoundGroups();
    },
);

const handleConfirm = (): void => {
    const title = localForm.title.trim();
    const content = localForm.content.trim();
    const topic = localForm.topic.trim();

    if (isNews.value) {
        if (!title) {
            uni.$u.toast("请输入标题");
            return;
        }
    } else if (!title && !content && !topic) {
        uni.$u.toast("请至少填写一项内容");
        return;
    }

    emit("confirm", {
        id: localForm.id,
        title,
        content: isNews.value ? "" : content,
        topic: isPublish.value ? topic : "",
        publish_title: isPublish.value ? "" : localForm.publish_title.trim(),
        publish_content: isPublish.value ? "" : localForm.publish_content.trim(),
        publish_topic: isPublish.value ? "" : localForm.publish_topic.trim(),
        music_group_id: isPublish.value ? 0 : Math.max(0, Number(localForm.music_group_id) || 0),
        material_group_id: isPublish.value ? 0 : localForm.material_group_ids[0] || 0,
        material_group_ids: isPublish.value ? [] : localForm.material_group_ids.slice(),
        copy_group_id: isPublish.value ? 0 : Math.max(0, Number(localForm.copy_group_id) || 0),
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

    &::after {
        content: "";
        @apply absolute inset-[-16rpx];
    }
}

.copy-pop {
    @apply h-full flex flex-col;
}

.copy-scroll-wrap {
    @apply grow min-h-0 px-[36rpx] pt-[36rpx];
}

.copy-footer {
    @apply px-[36rpx] pt-[24rpx] pb-[calc(40rpx+env(safe-area-inset-bottom))]
        border-[0] border-t-[2rpx] border-solid border-[#E7ECF2];
}

.copy-field {
    @apply mb-[36rpx];
}

.copy-label-row {
    @apply flex items-center justify-between mb-[14rpx];
}

.copy-label {
    @apply text-[26rpx] text-[#475971] font-semibold;
}

.copy-count {
    @apply text-[24rpx] text-[#647184] tabular-nums;
}

.copy-input-wrap {
    @apply min-h-[92rpx] rounded-[22rpx] bg-[#F9FBFD] border-[2rpx] border-solid border-[#DBE3EE] px-[24rpx] flex items-center;
}

.copy-input {
    @apply flex-1 min-w-0 h-[88rpx] bg-[transparent] text-[#26364E] text-[30rpx];
}

.copy-textarea-wrap {
    @apply rounded-[22rpx] bg-[#F9FBFD] border-[2rpx] border-solid border-[#DBE3EE] px-[24rpx] py-[22rpx];
}

.copy-textarea {
    @apply w-full h-[240rpx] bg-[transparent] text-[#26364E] text-[30rpx] leading-[1.6];
}

.copy-select {
    @apply min-h-[92rpx] flex items-center gap-[16rpx] px-[24rpx] py-[20rpx]
        rounded-[22rpx] border-[2rpx] border-solid border-[#DBE3EE] bg-[#F9FBFD]
        text-[30rpx] leading-[44rpx] text-[#26364E] active:opacity-70;
}

.copy-options {
    @apply mt-[12rpx] p-[8rpx] rounded-[22rpx] border-[2rpx] border-solid border-[#DBE3EE] bg-white;
}

.copy-option {
    @apply min-h-[88rpx] px-[20rpx] flex items-center gap-[16rpx] rounded-[16rpx]
        text-[28rpx] text-[#26364E] active:opacity-70;
}

.copy-option--on {
    @apply bg-[#EDF4FF] text-[#0761D9];
}

.copy-option-tip {
    @apply shrink-0 text-[22rpx] text-[#909399];
}

.copy-hint {
    @apply block mt-[12rpx] text-[24rpx] leading-[38rpx] text-[#647184];
}

.plain-btn {
    @apply m-0 p-0 leading-none border-none bg-[transparent];

    &::after {
        border: none;
    }
}
.copy-save {
    @apply h-[94rpx] rounded-[24rpx] bg-primary text-white text-[28rpx] font-semibold flex items-center justify-center active:opacity-80;
}
</style>

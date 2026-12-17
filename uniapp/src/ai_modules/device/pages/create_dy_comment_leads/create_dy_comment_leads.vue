<template>
    <view class="flex flex-col h-screen bg-[#F7F9FC]">
        <u-navbar
            title-bold
            title="抖音评论区获客"
            :border-bottom="false"
            :is-fixed="false"
            :background="{ background: '#ffffff' }" />

        <view
            class="flex-shrink-0 bg-white border-[0] border-b border-solid border-[#F0F2F5] px-6 pt-[24rpx] pb-[20rpx]">
            <steps :steps="STEPS" :step="currentStep" @step="handleStepClick" />
        </view>

        <view class="grow min-h-0 mt-[16rpx]">
            <scroll-view v-show="currentStep === 1" scroll-y class="h-full">
                <view class="px-4 pb-[120rpx] flex flex-col gap-[16rpx]">
                    <view
                        class="bg-white rounded-[28rpx] overflow-hidden shadow-[0_2rpx_12rpx_rgba(0,0,0,0.06),0_0_0_1rpx_rgba(0,0,0,0.04)]">
                        <view
                            class="flex items-center gap-[10rpx] px-[28rpx] py-[22rpx] border-[0] border-b border-solid border-[#F0F2F5]">
                            <view class="w-[6rpx] h-[32rpx] bg-primary rounded-full" />
                            <text class="text-[28rpx] font-extrabold text-[#0D1117]">视频搜索词</text>
                            <text v-if="formData.search_keywords.length" class="text-[24rpx] text-[#9CA3AF]">
                                ({{ formData.search_keywords.length }})
                            </text>
                            <view class="flex-1" />
                            <text
                                v-if="formData.search_keywords.length"
                                class="text-[26rpx] font-semibold text-primary mr-[16rpx]"
                                @click="handleClearKeywords('search')">
                                清空
                            </text>
                            <view
                                class="flex items-center gap-[6rpx] h-[56rpx] px-[20rpx] rounded-[14rpx] bg-[#EBF2FF]"
                                @click="showClueGenPopup = true">
                                <u-icon name="grid-fill" size="18" color="#0065fb" />
                                <text class="text-[24rpx] font-semibold text-primary">AI 生成</text>
                            </view>
                        </view>
                        <view class="px-[28rpx] py-[20rpx]">
                            <view class="flex flex-wrap gap-[12rpx]">
                                <view
                                    v-for="(word, index) in visibleSearchKeywords"
                                    :key="'s-' + index"
                                    class="flex items-center gap-[8rpx] bg-[#F7F9FC] rounded-[16rpx] px-[20rpx] py-[10rpx] border border-solid border-[#E5E9F0]"
                                    @click="openEdit('search', index)">
                                    <text>{{ word }}</text>
                                    <view @click.stop="formData.search_keywords.splice(index, 1)">
                                        <u-icon name="close" size="16" color="#9CA3AF" />
                                    </view>
                                </view>
                                <view
                                    class="h-[56rpx] px-[20rpx] rounded-[16rpx] bg-[#EBF2FF] flex items-center"
                                    @click="openEdit('search')">
                                    <text class="text-primary font-bold">+ 添加</text>
                                </view>
                            </view>
                            <view
                                v-if="formData.search_keywords.length > KEYWORD_COLLAPSED_COUNT"
                                class="flex items-center justify-center gap-[6rpx] mt-[20rpx]"
                                @click="searchExpanded = !searchExpanded">
                                <text class="text-[26rpx] text-[#9CA3AF]">
                                    {{ searchExpanded ? "收起" : `查看全部 ${formData.search_keywords.length} 条` }}
                                </text>
                                <u-icon
                                    :name="searchExpanded ? 'arrow-up' : 'arrow-down'"
                                    size="18"
                                    color="#9CA3AF" />
                            </view>
                            <text class="block mt-[16rpx] text-[22rpx] text-[#9CA3AF]">用于搜索同行视频，不走截流用一删一</text>
                        </view>
                    </view>

                    <view
                        class="bg-white rounded-[28rpx] overflow-hidden shadow-[0_2rpx_12rpx_rgba(0,0,0,0.06),0_0_0_1rpx_rgba(0,0,0,0.04)]">
                        <view
                            class="flex items-center gap-[10rpx] px-[28rpx] py-[22rpx] border-[0] border-b border-solid border-[#F0F2F5]">
                            <view class="w-[6rpx] h-[32rpx] bg-primary rounded-full" />
                            <text class="text-[28rpx] font-extrabold text-[#0D1117]">评论匹配词</text>
                            <text v-if="formData.match_keywords.length" class="text-[24rpx] text-[#9CA3AF]">
                                ({{ formData.match_keywords.length }})
                            </text>
                            <view class="flex-1" />
                            <text
                                v-if="formData.match_keywords.length"
                                class="text-[26rpx] font-semibold text-primary"
                                @click="handleClearKeywords('match')">
                                清空
                            </text>
                        </view>
                        <view class="px-[28rpx] py-[20rpx]">
                            <view class="flex flex-wrap gap-[12rpx]">
                                <view
                                    v-for="(word, index) in visibleMatchKeywords"
                                    :key="'m-' + index"
                                    class="flex items-center gap-[8rpx] bg-[#F7F9FC] rounded-[16rpx] px-[20rpx] py-[10rpx] border border-solid border-[#E5E9F0]"
                                    @click="openEdit('match', index)">
                                    <text>{{ word }}</text>
                                    <view @click.stop="formData.match_keywords.splice(index, 1)">
                                        <u-icon name="close" size="16" color="#9CA3AF" />
                                    </view>
                                </view>
                                <view
                                    class="h-[56rpx] px-[20rpx] rounded-[16rpx] bg-[#EBF2FF] flex items-center"
                                    @click="openEdit('match')">
                                    <text class="text-primary font-bold">+ 添加</text>
                                </view>
                            </view>
                            <view
                                v-if="formData.match_keywords.length > KEYWORD_COLLAPSED_COUNT"
                                class="flex items-center justify-center gap-[6rpx] mt-[20rpx]"
                                @click="matchExpanded = !matchExpanded">
                                <text class="text-[26rpx] text-[#9CA3AF]">
                                    {{ matchExpanded ? "收起" : `查看全部 ${formData.match_keywords.length} 条` }}
                                </text>
                                <u-icon
                                    :name="matchExpanded ? 'arrow-up' : 'arrow-down'"
                                    size="18"
                                    color="#9CA3AF" />
                            </view>
                            <text class="block mt-[16rpx] text-[22rpx] text-[#9CA3AF]">匹配到评论后进入用户主页抽号，不点赞、不关注、不评论、不私信</text>
                        </view>
                    </view>

                    <view
                        class="bg-white rounded-[28rpx] overflow-hidden shadow-[0_2rpx_12rpx_rgba(0,0,0,0.06),0_0_0_1rpx_rgba(0,0,0,0.04)]">
                        <view
                            class="flex items-center justify-between px-[28rpx] py-[22rpx] border-[0] border-b border-solid border-[#F0F2F5]">
                            <text class="text-[28rpx] font-extrabold text-[#0D1117]">提取手机号</text>
                            <u-switch v-model="formData.contact_phone" :active-value="1" :inactive-value="0" :size="36" />
                        </view>
                        <view class="flex items-center justify-between px-[28rpx] py-[22rpx] border-[0] border-b border-solid border-[#F0F2F5]">
                            <text class="text-[28rpx] font-extrabold text-[#0D1117]">提取微信号</text>
                            <u-switch v-model="formData.contact_wechat" :active-value="1" :inactive-value="0" :size="36" />
                        </view>
                        <view class="flex items-center justify-between px-[28rpx] py-[22rpx]">
                            <text class="text-[28rpx] font-extrabold text-[#0D1117]">获客上限</text>
                            <view class="flex items-center gap-[12rpx]">
                                <view
                                    class="w-[48rpx] h-[48rpx] rounded-[12rpx] bg-[#F7F9FC] flex items-center justify-center"
                                    @click="formData.send_num = Math.max(1, formData.send_num - 5)">
                                    <text class="text-[32rpx] text-[#4B5563]">-</text>
                                </view>
                                <text class="min-w-[48rpx] text-center text-[28rpx] font-bold">{{ formData.send_num }}</text>
                                <view
                                    class="w-[48rpx] h-[48rpx] rounded-[12rpx] bg-[#F7F9FC] flex items-center justify-center"
                                    @click="formData.send_num += 5">
                                    <text class="text-[32rpx] text-[#4B5563]">+</text>
                                </view>
                            </view>
                        </view>
                    </view>

                    <view
                        v-if="friendAddEnabled"
                        class="bg-white rounded-[28rpx] overflow-hidden shadow-[0_2rpx_12rpx_rgba(0,0,0,0.06),0_0_0_1rpx_rgba(0,0,0,0.04)]">
                        <view class="flex items-center justify-between px-[28rpx] py-[22rpx]">
                            <view class="flex-1 min-w-0 pr-[16rpx]">
                                <text class="text-[28rpx] font-extrabold text-[#0D1117]">自动添加好友</text>
                                <text class="block mt-[8rpx] text-[22rpx] text-[#9CA3AF] leading-relaxed">
                                    识别到联系方式后生成加好友任务，按下方节奏执行
                                </text>
                            </view>
                            <u-switch v-model="formData.add_type" :active-value="1" :inactive-value="0" :size="36" />
                        </view>
                        <view v-if="formData.add_type === 1" class="px-[28rpx] pb-[24rpx]">
                            <text class="block mb-[12rpx] text-xs text-[#9CA3AF]">加微微信</text>
                            <data-select v-model="selectedWechatIds" multiple :localdata="optionsData.wechatLists" />
                            <text class="block mt-[28rpx] mb-[12rpx] text-xs text-[#9CA3AF]">加微规则</text>
                            <view class="flex flex-wrap gap-[12rpx]">
                                <view
                                    v-for="item in ADD_RULE_LIST"
                                    :key="item.value"
                                    class="px-[20rpx] h-[64rpx] rounded-[16rpx] flex items-center border border-solid"
                                    :class="
                                        formData.add_rule === item.value
                                            ? 'border-primary bg-[#F8FBFF] text-primary'
                                            : 'border-[#E5E9F0] bg-[#F7F9FC] text-[#4B5563]'
                                    "
                                    @click="formData.add_rule = item.value">
                                    <text class="text-[24rpx] font-semibold">{{ item.label }}</text>
                                </view>
                            </view>
                            <view class="flex gap-[24rpx] mt-[28rpx]">
                                <view class="flex-1 min-w-0">
                                    <text class="block mb-[12rpx] text-xs text-[#9CA3AF]">当前执行</text>
                                    <view
                                        class="flex items-center gap-[12rpx] bg-[#F7F9FC] rounded-[16rpx] px-[20rpx] h-[80rpx] border border-solid border-[#E5E9F0]">
                                        <u-input v-model="formData.add_number" type="number" class="flex-1" />
                                        <text class="text-[24rpx] text-[#86909C] flex-shrink-0">次</text>
                                    </view>
                                </view>
                                <view class="flex-1 min-w-0">
                                    <text class="block mb-[12rpx] text-xs text-[#9CA3AF]">每次间隔</text>
                                    <view
                                        class="flex items-center gap-[12rpx] bg-[#F7F9FC] rounded-[16rpx] px-[20rpx] h-[80rpx] border border-solid border-[#E5E9F0]">
                                        <u-input v-model="formData.add_interval_time" type="number" class="flex-1" />
                                        <text class="text-[24rpx] text-[#86909C] flex-shrink-0">分钟</text>
                                    </view>
                                </view>
                            </view>
                        </view>
                        <view class="flex items-center justify-between px-[28rpx] py-[22rpx] border-[0] border-t border-solid border-[#F0F2F5]">
                            <view class="flex-1 min-w-0 pr-[16rpx]">
                                <text class="text-[28rpx] font-extrabold text-[#0D1117]">加好友备注内容</text>
                                <text class="block mt-[8rpx] text-[22rpx] text-[#9CA3AF]">
                                    {{ formData.add_remark_enable === 1 ? '好友验证语，随机取一条发' : '不带备注' }}
                                </text>
                            </view>
                            <u-switch
                                v-model="formData.add_remark_enable"
                                :active-value="1"
                                :inactive-value="0"
                                :size="36"
                                :disabled="formData.add_type !== 1" />
                        </view>
                        <view v-if="formData.add_type === 1 && formData.add_remark_enable === 1" class="px-[28rpx] pb-[24rpx]">
                            <view class="flex flex-wrap gap-[12rpx]">
                                <view
                                    v-for="(word, index) in formData.remarks"
                                    :key="'r-' + index"
                                    class="flex items-center gap-[8rpx] bg-[#F7F9FC] rounded-[16rpx] px-[20rpx] py-[10rpx] border border-solid border-[#E5E9F0]"
                                    @click="openRemarkEdit(index)">
                                    <text>{{ word }}</text>
                                    <view @click.stop="formData.remarks.splice(index, 1)">
                                        <u-icon name="close" size="16" color="#9CA3AF" />
                                    </view>
                                </view>
                                <view
                                    class="h-[56rpx] px-[20rpx] rounded-[16rpx] bg-[#EBF2FF] flex items-center"
                                    @click="openRemarkEdit()">
                                    <text class="text-primary font-bold">+ 新增备注</text>
                                </view>
                            </view>
                            <text class="block mt-[16rpx] text-[22rpx] text-[#9CA3AF] leading-relaxed">
                                带上来源（「抖音看到的」）通过率明显更高。
                            </text>
                        </view>
                    </view>
                </view>
            </scroll-view>

            <scroll-view v-show="currentStep === 2" scroll-y class="h-full">
                <view class="px-4 pb-[120rpx]">
                    <base-setting
                        v-model="formData"
                        :current-frequency="currentFrequency"
                        @change-frequency="currentFrequency = $event" />
                    <view v-if="taskErrorMsg" class="mt-[16rpx] bg-white rounded-[28rpx] px-[28rpx] py-[20rpx]">
                        <text class="text-[#EF4444]">{{ taskErrorMsg }}</text>
                    </view>
                </view>
            </scroll-view>
        </view>

        <view
            class="flex-shrink-0 bg-white border-[0] border-t border-solid border-[#F0F2F5] px-4 pt-[20rpx] pb-[calc(20rpx+env(safe-area-inset-bottom))] flex items-center gap-[16rpx]"
            :class="currentStep === 1 ? 'justify-end' : 'justify-between'">
            <view
                v-if="currentStep !== 1"
                class="h-[96rpx] px-[40rpx] rounded-[24rpx] flex items-center border border-solid border-[#E5E9F0] bg-white"
                @click="currentStep = 1">
                <text class="text-[28rpx] font-semibold text-[#4B5563]">上一步</text>
            </view>
            <view
                v-if="currentStep === 1"
                class="flex-1 h-[96rpx] rounded-[24rpx] flex items-center justify-center"
                :style="canNext ? 'background: linear-gradient(135deg, #0065fb 0%, #0ea5e9 100%)' : 'background: #C0C4CC'"
                @click="goNext">
                <text class="text-[30rpx] font-bold text-white">下一步</text>
            </view>
            <view
                v-else
                class="flex-1 h-[96rpx] rounded-[24rpx] flex items-center justify-center"
                style="background: linear-gradient(135deg, #0065fb 0%, #0ea5e9 100%)"
                @click="handleCreateTask">
                <text class="text-[32rpx] font-extrabold text-white">创建任务</text>
            </view>
        </view>

        <keywords-edit ref="keywordsEditRef" v-model="showKeywordsEdit" :title="editTitle" @confirm="handleEditConfirm" />
        <clue-gen-pop
            v-model="showClueGenPopup"
            :scene="TokensSceneEnum.DY_COMMENT_LEADS_AI_CLUE"
            @confirm="handleClueGenConfirm" />
        <task-conflict-dialog
            v-if="showTaskMsgPop"
            v-model="showTaskMsgPop"
            :messages="taskMsgPopContent"
            @close="showTaskMsgPop = false"
            @confirm="handleTaskMsgPopConfirm" />
        <confirm-dialog
            v-model="showCreateTaskSuccessDialog"
            center
            confirm-text="确定"
            content="创建成功，回到首页？"
            @close="handleCreateTaskSuccess"
            @confirm="handleCreateTaskSuccess" />
    </view>
</template>

<script setup lang="ts">
import { checkTaskPublishTime, createDyCommentLeadsTask, getDyCommentLeadsHistory, getPublishAccountList } from "@/api/device";
import { ListenerTypeEnum } from "@/ai_modules/device/enums";
import { AppTypeEnum, TokensSceneEnum } from "@/enums/appEnums";
import { useDictOptions } from "@/hooks/useDictOptions";
import { useEventBusManager } from "@/hooks/useEventBusManager";
import { useAppStore } from "@/stores/app";
import WechatOA from "@/utils/wechat";
import Steps from "@/ai_modules/device/components/steps/steps.vue";
import KeywordsEdit from "@/ai_modules/device/components/keywords-edit/keywords-edit.vue";
import ClueGenPop from "@/ai_modules/device/components/clue-gen-pop/clue-gen-pop.vue";
import TaskConflictDialog from "@/ai_modules/device/components/task-conflict-dialog/task-conflict-dialog.vue";
import BaseSetting from "@/ai_modules/device/components/base-setting/base-setting.vue";
import DataSelect from "@/components/data-select/data-select.vue";
import { DEFAULT_REMARK_LIST } from "@/ai_modules/device/pages/create_account_search/hooks/types";

const ADD_RULE_LIST = [
    { value: "all", label: "全部" },
    { value: "phone", label: "仅手机号" },
    { value: "wechat", label: "仅微信号" },
    { value: "phone_first", label: "手机号优先" },
];

const STEPS = [
    { step: 1, title: "设置词" },
    { step: 2, title: "设定时间" },
];

const makeName = () => {
    const d = new Date();
    const p = (n: number) => String(n).padStart(2, "0");
    return `抖音评论区获客任务${d.getFullYear()}${p(d.getMonth() + 1)}${p(d.getDate())}${p(d.getHours())}${p(d.getMinutes())}`;
};

const appStore = useAppStore();
const friendAddEnabled = computed(() => appStore.getManualTaskSwitch.dy_comment_leads_friend_add);

const formData = reactive({
    name: makeName(),
    search_keywords: [] as string[],
    match_keywords: [] as string[],
    contact_phone: 1,
    contact_wechat: 1,
    send_num: 30,
    add_type: friendAddEnabled.value ? 1 : 0,
    add_rule: "all",
    wechat_id: "",
    add_number: 15,
    add_interval_time: 10,
    add_remark_enable: friendAddEnabled.value ? 1 : 0,
    remarks: [...DEFAULT_REMARK_LIST],
    device_codes: [] as string[],
    task_frep: 1,
    custom_date: [] as string[],
    time_config: [
        uni.$u.timeFormat(new Date(), "hh:MM"),
        uni.$u.timeFormat(new Date(Date.now() + 30 * 60 * 1000), "hh:MM"),
    ],
    task_exec_type: 1,
    minutes: 15,
    task_ids: [] as any[],
});

watch(friendAddEnabled, (enabled) => {
    if (!enabled) {
        formData.add_type = 0;
        formData.add_remark_enable = 0;
    }
});

watch(
    () => formData.add_type,
    (value) => {
        if (value !== 1) formData.add_remark_enable = 0;
    }
);

onShow(() => {
    appStore.refreshManualTaskSwitch();
});

const { optionsData } = useDictOptions<{ wechatLists: any[] }>({
    wechatLists: {
        api: getPublishAccountList,
        params: { page_size: 9999, type: AppTypeEnum.WECHAT },
        transformData: (res: any) =>
            res.lists?.map((item: any) => ({ text: item.nickname, value: item.account })),
    },
});

const selectedWechatIds = computed({
    get: () => formData.wechat_id.split(",").filter(Boolean),
    set: (value: string[]) => (formData.wechat_id = value.join(",")),
});

const currentStep = ref(1);
const currentFrequency = ref(0);
const taskErrorMsg = ref("");
const showTaskMsgPop = ref(false);
const taskMsgPopContent = ref<string[]>([]);
const showCreateTaskSuccessDialog = ref(false);
const keywordsEditRef = ref<InstanceType<typeof KeywordsEdit>>();
const showKeywordsEdit = ref(false);
const showClueGenPopup = ref(false);
const editTarget = ref<"search" | "match" | "remark">("search");
const editIndex = ref(-1);
const editTitle = computed(() => {
    if (editTarget.value === "search") return "视频搜索词";
    if (editTarget.value === "match") return "评论匹配词";
    return "好友验证语";
});
const canNext = computed(
    () => formData.search_keywords.length > 0 && formData.match_keywords.length > 0,
);
const historySearchSnapshot = ref<string[]>([]);
const historyMatchSnapshot = ref<string[]>([]);
const KEYWORD_COLLAPSED_COUNT = 2;
const searchExpanded = ref(false);
const matchExpanded = ref(false);
const visibleSearchKeywords = computed(() =>
    searchExpanded.value
        ? formData.search_keywords
        : formData.search_keywords.slice(0, KEYWORD_COLLAPSED_COUNT),
);
const visibleMatchKeywords = computed(() =>
    matchExpanded.value
        ? formData.match_keywords
        : formData.match_keywords.slice(0, KEYWORD_COLLAPSED_COUNT),
);

const handleClearKeywords = (target: "search" | "match") => {
    const list = targetList(target);
    if (!list.length) return;
    uni.showModal({
        title: "提示",
        content: `清空全部 ${list.length} 条？`,
        success: (res) => {
            if (!res.confirm) return;
            list.splice(0, list.length);
            if (target === "search") searchExpanded.value = false;
            else matchExpanded.value = false;
        },
    });
};

const applyHistory = (list: unknown, target: string[]) => {
    if (!Array.isArray(list) || !list.length) return;
    const words = list.map((item: any) => String(item).trim()).filter(Boolean);
    if (!words.length) return;
    target.splice(0, target.length, ...words);
};

const queryHistory = async () => {
    try {
        const res: any = await getDyCommentLeadsHistory();
        if (!res) return;
        applyHistory(res.search_keywords, formData.search_keywords);
        applyHistory(res.match_keywords, formData.match_keywords);
        applyHistory(res.remarks, formData.remarks);
        if (formData.search_keywords.length) {
            historySearchSnapshot.value = [...formData.search_keywords];
        }
        if (formData.match_keywords.length) {
            historyMatchSnapshot.value = [...formData.match_keywords];
        }
    } catch (error) {
        console.error("[dyCommentLeads] 历史记录获取失败", error);
    }
};

onMounted(queryHistory);

const buildRemovedKeywords = (snapshot: string[], current: string[]) => {
    const keep = new Set(current.map((item) => item.trim()));
    return snapshot.filter((item) => !keep.has(item));
};

const { on } = useEventBusManager();
on("confirm", (res: any) => {
    const { type, data } = res;
    if (type === ListenerTypeEnum.CHOOSE_DEVICE) {
        formData.device_codes = data ?? [];
    }
    if (type === ListenerTypeEnum.CHOOSE_DATE) {
        formData.custom_date = data?.length ? data : [];
        currentFrequency.value = data?.length ? 5 : 0;
    }
});

const handleStepClick = (step: number) => {
    if (step === 2 && !canNext.value) {
        uni.$u.toast("请先填写视频搜索词和评论匹配词");
        return;
    }
    currentStep.value = step;
};

const goNext = () => {
    if (!canNext.value) {
        uni.$u.toast("请先填写视频搜索词和评论匹配词");
        return;
    }
    currentStep.value = 2;
};

const targetList = (target: "search" | "match" | "remark") => {
    if (target === "search") return formData.search_keywords;
    if (target === "match") return formData.match_keywords;
    return formData.remarks;
};

const openEdit = (target: "search" | "match", index = -1) => {
    editTarget.value = target;
    editIndex.value = index;
    const list = targetList(target);
    keywordsEditRef.value?.setFormData(index === -1 ? "" : list[index]);
    showKeywordsEdit.value = true;
};

const openRemarkEdit = (index = -1) => {
    editTarget.value = "remark";
    editIndex.value = index;
    keywordsEditRef.value?.setFormData(index === -1 ? "" : formData.remarks[index]);
    showKeywordsEdit.value = true;
};

const handleEditConfirm = (value: string) => {
    const text = value.trim();
    if (!text) return;
    const list = targetList(editTarget.value);
    if (list.includes(text) && list.indexOf(text) !== editIndex.value) {
        uni.$u.toast("已经有这一条了");
        return;
    }
    if (editIndex.value === -1) {
        if (editTarget.value === "search") list.unshift(text);
        else list.push(text);
    } else list[editIndex.value] = text;
    editIndex.value = -1;
};

const handleClueGenConfirm = (list: any[]) => {
    const target = formData.search_keywords;
    const fresh = list
        .map((item: any) => (typeof item === "string" ? item : item?.name ?? item?.content ?? ""))
        .map((item: string) => item.trim())
        .filter((item: string) => item && !target.includes(item));
    if (!fresh.length) {
        uni.$u.toast("这批词都已经在列表里了");
        return;
    }
    target.unshift(...fresh);
    uni.$u.toast(`AI 补了 ${fresh.length} 个词，不合适可以删掉`);
};

const validate = (): string | null => {
    if (!formData.search_keywords.length) return "请填写视频搜索词";
    if (!formData.match_keywords.length) return "请填写评论匹配词";
    if (!formData.contact_phone && !formData.contact_wechat) return "请至少选择提取手机号或微信号";
    if (formData.add_type === 1 && !formData.wechat_id) return "还没选加微微信";
    if (formData.add_type === 1 && formData.add_remark_enable === 1 && !formData.remarks.length)
        return "加好友备注至少留一条，或关掉备注开关";
    if (!formData.device_codes.length) return "请选择执行设备";
    if (formData.task_exec_type === 1) {
        if (formData.minutes < 1) return "执行时间不能小于1分钟";
    } else if (!formData.time_config[0] || !formData.time_config[1]) {
        return "请选择任务时间";
    }
    return null;
};

const buildPayload = () => ({
    name: formData.name,
    device_codes: formData.device_codes,
    industry: formData.search_keywords,
    filter: formData.match_keywords,
    contact_phone: formData.contact_phone,
    contact_wechat: formData.contact_wechat,
    send_num: formData.send_num,
    add_type: friendAddEnabled.value ? formData.add_type : 0,
    add_rule: formData.add_rule,
    wechat_id: formData.wechat_id,
    add_number: Number(formData.add_number) || 15,
    add_interval_time: Number(formData.add_interval_time) || 10,
    add_remark_enable: formData.add_type === 1 ? formData.add_remark_enable : 0,
    remarks: formData.remarks,
    task_exec_type: formData.task_exec_type,
    minutes: formData.minutes,
    time_config:
        formData.task_exec_type === 1
            ? formData.time_config
            : [`${formData.time_config[0]}-${formData.time_config[1]}`],
    task_date: formData.custom_date,
    task_frep: currentFrequency.value || 1,
    task_ids: formData.task_ids,
    removed_search_keywords: buildRemovedKeywords(historySearchSnapshot.value, formData.search_keywords),
    removed_match_keywords: buildRemovedKeywords(historyMatchSnapshot.value, formData.match_keywords),
});

const executeCreateTask = async () => {
    uni.showLoading({ title: "创建中...", mask: true });
    try {
        await createDyCommentLeadsTask(buildPayload());
        showCreateTaskSuccessDialog.value = true;
        WechatOA.notify();
    } catch (error: any) {
        if (typeof error === "string" && error.includes("24小时自动执行任务")) {
            uni.showModal({
                title: "提示",
                content: "您已开启24小时自动执行任务，无法创建手动任务，如需手动创建任务，请先关闭24小时托管。",
                success: (res) => {
                    if (res.confirm) uni.$u.route({ url: "/ai_modules/device/pages/index/index" });
                },
            });
        } else {
            taskErrorMsg.value = error;
            uni.showToast({ title: error, icon: "none", duration: 3000 });
        }
    } finally {
        uni.hideLoading();
    }
};

const handleCreateTask = async () => {
    if (formData.add_type === 1 && !friendAddEnabled.value) {
        formData.add_type = 0;
        formData.add_remark_enable = 0;
        uni.$u.toast("后台已关闭自动加好友，本次仅创建获客任务");
    }
    const errMsg = validate();
    if (errMsg) {
        uni.$u.toast(errMsg);
        return;
    }
    if (formData.task_exec_type !== 1) {
        await executeCreateTask();
        return;
    }
    uni.showLoading({ title: "检测冲突中...", mask: true });
    try {
        const { messages, task_ids } = await checkTaskPublishTime({
            device_codes: formData.device_codes,
            minutes: formData.minutes,
        });
        uni.hideLoading();
        if (messages?.length) {
            taskMsgPopContent.value = messages;
            formData.task_ids = task_ids;
            showTaskMsgPop.value = true;
            return;
        }
        await executeCreateTask();
    } catch (error: any) {
        uni.hideLoading();
        taskErrorMsg.value = error;
        uni.$u.toast(error);
    }
};

const handleTaskMsgPopConfirm = () => {
    showTaskMsgPop.value = false;
    executeCreateTask();
};

const handleCreateTaskSuccess = () => {
    showCreateTaskSuccessDialog.value = false;
    uni.navigateBack();
};
</script>

<style scoped></style>

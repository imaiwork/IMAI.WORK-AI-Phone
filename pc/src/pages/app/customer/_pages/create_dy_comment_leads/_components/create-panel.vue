<template>
    <div class="h-full bg-white rounded-2xl flex flex-col min-w-[1000px] border border-br overflow-hidden">
        <div
            class="flex-shrink-0 flex items-center justify-between px-8 h-[80px] border-b border-br-extra-light bg-white z-10">
            <div class="flex items-center gap-2 cursor-pointer group" @click="emit('back')">
                <div
                    class="w-8 h-8 rounded-full bg-gray-50 flex items-center justify-center group-hover:bg-blue-50 transition-colors">
                    <span class="text-tx-regular group-hover:text-primary leading-[0]">
                        <Icon name="el-icon-ArrowLeft"></Icon>
                    </span>
                </div>
                <div class="text-sm font-medium text-tx-regular">返回列表</div>
            </div>
            <div class="flex items-center gap-3">
                <ElButton
                    type="primary"
                    class="!rounded-full !h-11 px-8 !font-black shadow-light hover:scale-105 active:scale-95 transition-all"
                    :loading="isLock"
                    @click="lockFn">
                    确认发布任务
                </ElButton>
            </div>
        </div>

        <div class="grow min-h-0 bg-gray-50/50">
            <ElScrollbar>
                <div class="w-[640px] mx-auto py-10 pb-24">
                    <div class="mb-8">
                        <h1 class="text-3xl font-[900] text-gray-950">创建抖音评论区获客任务</h1>
                        <p class="text-sm text-tx-secondary mt-2">匹配评论关键词，打开主页提取手机号/微信号</p>
                    </div>

                    <div class="flex flex-col gap-y-3">
                        <div class="bg-white p-6 rounded-2xl border border-br-extra-light">
                            <div class="text-base font-black mb-6 flex items-center gap-2">
                                <span class="w-1 h-4 bg-primary rounded-full"></span>
                                基本信息
                            </div>
                            <div class="space-y-3">
                                <div>
                                    <ElFormItem label="任务名称" tip="给任务起一个好记的名字" />
                                    <ElInput
                                        v-model="formData.name"
                                        placeholder="例如：美妆评论区获客"
                                        class="custom-input"
                                        maxlength="30"
                                        show-word-limit
                                        clearable />
                                </div>
                                <div>
                                    <ElFormItem label="执行设备" />
                                    <ElSelect
                                        v-model="formData.device_codes"
                                        multiple
                                        collapse-tags
                                        class="custom-select w-full"
                                        placeholder="请选择已绑定抖音号的设备">
                                        <ElOption
                                            v-for="item in deviceOptions.deviceLists"
                                            :key="item.device_code"
                                            :label="item.device_name"
                                            :value="item.device_code" />
                                    </ElSelect>
                                </div>
                            </div>
                        </div>

                        <div class="bg-white p-6 rounded-2xl border border-br-extra-light">
                            <div class="flex justify-between items-center mb-6">
                                <div class="text-base font-black flex items-center gap-2">
                                    <span class="w-1 h-4 bg-primary rounded-full"></span>
                                    视频搜索词
                                    <span
                                        v-if="formData.search_keywords.length"
                                        class="text-xs font-medium text-tx-placeholder">
                                        ({{ formData.search_keywords.length }})
                                    </span>
                                </div>
                                <div class="flex gap-2">
                                    <ElButton
                                        v-if="trimmed(formData.search_keywords).length"
                                        type="primary"
                                        link
                                        class="!text-xs font-medium"
                                        @click="handleClearKeywords('search')">
                                        清空
                                    </ElButton>
                                    <ElButton
                                        type="primary"
                                        link
                                        class="!text-xs font-medium"
                                        @click="handleAddKeyword('search', 'ai')">
                                        <Icon name="el-icon-MagicStick" />
                                        <span class="ml-1">AI 智能扩词</span>
                                    </ElButton>
                                    <ElButton
                                        type="info"
                                        link
                                        class="!text-xs font-medium"
                                        @click="handleAddKeyword('search', 'manual')">
                                        <Icon name="el-icon-Plus" />
                                        <span class="ml-1">手动添加</span>
                                    </ElButton>
                                </div>
                            </div>
                            <div class="space-y-3 max-h-[320px] overflow-y-auto pr-2 custom-scrollbar">
                                <div
                                    v-for="(item, index) in visibleSearchKeywords"
                                    :key="'s-' + index"
                                    class="flex items-center gap-3 bg-gray-50 p-2 rounded-xl border border-[transparent] hover:border-br-light hover:bg-white transition-all group">
                                    <div
                                        class="w-8 h-8 flex-shrink-0 rounded-lg bg-white shadow-sm flex items-center justify-center text-xs font-medium text-tx-secondary group-hover:text-primary">
                                        {{ index + 1 }}
                                    </div>
                                    <ElInput
                                        v-model="formData.search_keywords[index]"
                                        placeholder="请输入视频搜索词"
                                        class="flex-1 keyword-input" />
                                    <div
                                        @click="handleKeywordDelete('search', index)"
                                        class="p-2 cursor-pointer opacity-0 group-hover:opacity-100 text-tx-placeholder hover:text-danger transition-all">
                                        <Icon name="el-icon-Delete" :size="16" />
                                    </div>
                                </div>
                            </div>
                            <div
                                v-if="formData.search_keywords.length > KEYWORD_COLLAPSED_COUNT"
                                class="flex items-center justify-center gap-1 mt-3 cursor-pointer text-xs text-tx-placeholder"
                                @click="searchExpanded = !searchExpanded">
                                {{ searchExpanded ? "收起" : `查看全部 ${formData.search_keywords.length} 条` }}
                            </div>
                            <p class="text-xs text-tx-placeholder mt-3">用于搜索同行视频，不走截流用一删一</p>
                        </div>

                        <div class="bg-white p-6 rounded-2xl border border-br-extra-light">
                            <div class="flex justify-between items-center mb-6">
                                <div class="text-base font-black flex items-center gap-2">
                                    <span class="w-1 h-4 bg-primary rounded-full"></span>
                                    评论匹配词
                                    <span
                                        v-if="formData.match_keywords.length"
                                        class="text-xs font-medium text-tx-placeholder">
                                        ({{ formData.match_keywords.length }})
                                    </span>
                                </div>
                                <div class="flex gap-2">
                                    <ElButton
                                        v-if="trimmed(formData.match_keywords).length"
                                        type="primary"
                                        link
                                        class="!text-xs font-medium"
                                        @click="handleClearKeywords('match')">
                                        清空
                                    </ElButton>
                                    <ElButton
                                        type="info"
                                        link
                                        class="!text-xs font-medium"
                                        @click="handleAddKeyword('match', 'manual')">
                                        <Icon name="el-icon-Plus" />
                                        <span class="ml-1">手动添加</span>
                                    </ElButton>
                                </div>
                            </div>
                            <div class="space-y-3 max-h-[320px] overflow-y-auto pr-2 custom-scrollbar">
                                <div
                                    v-for="(item, index) in visibleMatchKeywords"
                                    :key="'m-' + index"
                                    class="flex items-center gap-3 bg-gray-50 p-2 rounded-xl border border-[transparent] hover:border-br-light hover:bg-white transition-all group">
                                    <div
                                        class="w-8 h-8 flex-shrink-0 rounded-lg bg-white shadow-sm flex items-center justify-center text-xs font-medium text-tx-secondary group-hover:text-primary">
                                        {{ index + 1 }}
                                    </div>
                                    <ElInput
                                        v-model="formData.match_keywords[index]"
                                        placeholder="请输入评论匹配词"
                                        class="flex-1 keyword-input" />
                                    <div
                                        @click="handleKeywordDelete('match', index)"
                                        class="p-2 cursor-pointer opacity-0 group-hover:opacity-100 text-tx-placeholder hover:text-danger transition-all">
                                        <Icon name="el-icon-Delete" :size="16" />
                                    </div>
                                </div>
                            </div>
                            <div
                                v-if="formData.match_keywords.length > KEYWORD_COLLAPSED_COUNT"
                                class="flex items-center justify-center gap-1 mt-3 cursor-pointer text-xs text-tx-placeholder"
                                @click="matchExpanded = !matchExpanded">
                                {{ matchExpanded ? "收起" : `查看全部 ${formData.match_keywords.length} 条` }}
                            </div>
                            <p class="text-xs text-tx-placeholder mt-3">
                                匹配到评论后进入用户主页抽号，不点赞、不关注、不评论、不私信
                            </p>
                        </div>

                        <div class="bg-white p-6 rounded-2xl border border-br-extra-light">
                            <div class="text-base font-black mb-6 flex items-center gap-2">
                                <span class="w-1 h-4 bg-primary rounded-full"></span>
                                提取设置
                            </div>
                            <div class="space-y-4">
                                <div
                                    class="flex items-center justify-between h-12 px-4 bg-slate-50 rounded-xl">
                                    <span class="text-sm font-medium text-tx-regular">提取手机号</span>
                                    <ElSwitch
                                        v-model="formData.contact_phone"
                                        :active-value="1"
                                        :inactive-value="0" />
                                </div>
                                <div
                                    class="flex items-center justify-between h-12 px-4 bg-slate-50 rounded-xl">
                                    <span class="text-sm font-medium text-tx-regular">提取微信号</span>
                                    <ElSwitch
                                        v-model="formData.contact_wechat"
                                        :active-value="1"
                                        :inactive-value="0" />
                                </div>
                                <div>
                                    <ElFormItem label="获客上限" tip="本任务最多提取多少条有效线索" />
                                    <ElInputNumber
                                        v-model="formData.send_num"
                                        :min="1"
                                        :max="999"
                                        :step="5"
                                        controls-position="right"
                                        class="!w-full" />
                                </div>
                            </div>
                        </div>

                        <div
                            v-if="friendAddEnabled"
                            class="bg-white p-6 rounded-2xl border border-br-extra-light">
                            <div class="flex justify-between items-center mb-6">
                                <div class="text-base font-black flex items-center gap-2">
                                    <span class="w-1 h-4 bg-orange-500 rounded-full"></span>
                                    自动加好友设置
                                </div>
                                <ElSwitch
                                    v-model="formData.add_type"
                                    :active-value="1"
                                    :inactive-value="0" />
                            </div>
                            <div v-if="formData.add_type === 1" class="space-y-5">
                                <div class="grid grid-cols-2 gap-4">
                                    <div>
                                        <ElFormItem label="加微微信" tip="选择执行加好友的微信号">
                                            <ElSelect
                                                v-model="formData.wechat_id"
                                                multiple
                                                collapse-tags
                                                class="custom-select w-full"
                                                placeholder="选择微信号">
                                                <ElOption
                                                    v-for="item in deviceOptions.wechatLists"
                                                    :key="item.account"
                                                    :label="item.nickname"
                                                    :value="item.account" />
                                            </ElSelect>
                                        </ElFormItem>
                                    </div>
                                    <div>
                                        <ElFormItem label="加微规则">
                                            <ElSelect v-model="formData.add_rule" class="custom-select w-full">
                                                <ElOption
                                                    v-for="opt in ADD_RULE_OPTIONS"
                                                    :key="opt.value"
                                                    :label="opt.label"
                                                    :value="opt.value" />
                                            </ElSelect>
                                        </ElFormItem>
                                    </div>
                                </div>
                                <div class="grid grid-cols-2 gap-4">
                                    <div>
                                        <ElFormItem label="每次新增数量" tip="每次连续加多少人">
                                            <ElInputNumber
                                                v-model="formData.add_number"
                                                :min="1"
                                                :max="50"
                                                controls-position="right"
                                                class="!w-full" />
                                        </ElFormItem>
                                    </div>
                                    <div>
                                        <ElFormItem label="每次间隔（分钟）">
                                            <ElInputNumber
                                                v-model="formData.add_interval_time"
                                                :min="1"
                                                :max="60"
                                                controls-position="right"
                                                class="!w-full" />
                                        </ElFormItem>
                                    </div>
                                </div>
                                <div class="bg-slate-50 rounded-xl p-4">
                                    <div class="flex items-center justify-between mb-3">
                                        <span class="text-sm font-medium text-tx-regular">加好友备注内容</span>
                                        <ElSwitch
                                            v-model="formData.add_remark_enable"
                                            :active-value="1"
                                            :inactive-value="0" />
                                    </div>
                                    <template v-if="formData.add_remark_enable === 1">
                                        <div class="flex flex-wrap gap-2.5">
                                            <div
                                                v-for="(item, index) in formData.remarks"
                                                :key="index"
                                                class="bg-white border border-slate-100 pl-3 pr-2 py-2 rounded-xl flex items-center shadow-sm group hover:border-primary transition-all">
                                                <input
                                                    v-model="formData.remarks[index]"
                                                    type="text"
                                                    placeholder="请输入备注"
                                                    class="bg-transparent outline-none text-xs font-medium text-slate-600 w-40" />
                                                <button
                                                    @click="formData.remarks.splice(index, 1)"
                                                    class="w-5 h-5 rounded-md bg-slate-100 text-slate-400 hover:bg-red-500 hover:text-white transition-colors flex items-center justify-center ml-2">
                                                    <Icon name="el-icon-Close" :size="10" />
                                                </button>
                                            </div>
                                            <button
                                                @click="formData.remarks.push('')"
                                                class="h-[34px] px-4 rounded-xl border-2 border-dashed border-[#0065fb]/30 text-primary hover:bg-primary hover:text-white transition-all flex items-center gap-2 text-xs font-black">
                                                <Icon name="el-icon-Plus" /> 添加备注
                                            </button>
                                        </div>
                                        <p class="text-xs text-tx-placeholder mt-3">
                                            随机取一条发，带上来源（「抖音看到的」）通过率明显更高。
                                        </p>
                                    </template>
                                    <template v-else>
                                        <p class="text-xs text-tx-placeholder leading-relaxed">
                                            已关闭。发好友申请时不带验证语，通过率会低一些。
                                        </p>
                                    </template>
                                </div>
                            </div>
                            <div
                                v-else
                                class="p-3 rounded-xl bg-[#F2F7FF] border border-[#D6E6FF] text-xs text-[#2A5FAE]">
                                已关闭。识别到的联系方式只存进客资库，不会自动去加。
                            </div>
                        </div>

                        <div class="bg-white p-6 rounded-2xl border border-br-extra-light">
                            <div class="text-base font-black mb-6 flex items-center gap-2">
                                <span class="w-1 h-4 bg-primary rounded-full"></span>
                                执行方式与频率
                            </div>
                            <div class="space-y-6">
                                <div>
                                    <div class="text-sm font-medium text-tx-regular mb-4">执行类型</div>
                                    <div class="bg-slate-50 rounded-2xl p-1.5 inline-flex w-full">
                                        <div
                                            v-for="opt in taskExecTypeOptions"
                                            :key="opt.value"
                                            @click="formData.task_exec_type = opt.value"
                                            :class="[
                                                'flex-1 py-3 text-center text-sm font-black rounded-xl cursor-pointer transition-all duration-300 flex items-center justify-center gap-2',
                                                formData.task_exec_type === opt.value
                                                    ? 'bg-white text-primary shadow-sm'
                                                    : 'text-slate-400 hover:text-slate-600',
                                            ]">
                                            <Icon :name="opt.icon" :size="16" />
                                            <span>{{ opt.label }}</span>
                                        </div>
                                    </div>
                                </div>

                                <div v-if="formData.task_exec_type === 1" class="space-y-4">
                                    <div
                                        class="p-3 rounded-2xl border border-slate-100 bg-gradient-to-r from-[#eff6ff]/50 to-[#e0e7ff]/50">
                                        <div class="flex justify-between items-center mb-4">
                                            <div>
                                                <div class="text-sm font-black text-slate-700 mb-1">任务执行时长</div>
                                                <div class="text-xs text-slate-400">
                                                    当内容执行完成后，任务会根据设定时间提前结束
                                                </div>
                                            </div>
                                            <div class="flex items-center gap-3">
                                                <button
                                                    @click="handleExecuteMinuteChange(-1)"
                                                    class="w-10 h-10 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 flex items-center justify-center transition-colors">
                                                    <Icon name="el-icon-Minus" :size="16" />
                                                </button>
                                                <div class="flex items-center gap-1 min-w-[80px] justify-center">
                                                    <ElInput
                                                        v-model="formData.minutes"
                                                        v-number-input="{ min: 1, max: 9999 }"
                                                        class="!w-16 text-center font-bold" />
                                                    <span class="text-sm text-slate-500">分钟</span>
                                                </div>
                                                <button
                                                    @click="handleExecuteMinuteChange(1)"
                                                    class="w-10 h-10 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 flex items-center justify-center transition-colors">
                                                    <Icon name="el-icon-Plus" :size="16" />
                                                </button>
                                            </div>
                                        </div>
                                        <div class="bg-blue-50 rounded-xl p-3 border border-blue-100">
                                            <div class="flex items-center gap-2 text-blue-600">
                                                <Icon name="el-icon-InfoFilled" :size="14" />
                                                <span class="text-xs font-medium">立即执行模式</span>
                                            </div>
                                            <div class="text-xs text-blue-500 mt-1">
                                                任务将在确认后立即开始执行，请确保设备在线
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div v-if="formData.task_exec_type === 0">
                                    <div class="text-sm font-medium text-tx-regular mb-4">执行周期</div>
                                    <div class="flex flex-wrap gap-2">
                                        <div
                                            v-for="item in [1, 3, 5, 10, 30]"
                                            :key="item"
                                            class="px-5 py-2 rounded-xl cursor-pointer text-sm font-medium transition-all border"
                                            :class="
                                                formData.task_frep == item && currentFrequency != 5
                                                    ? 'bg-primary text-white border-primary shadow-light'
                                                    : 'bg-white text-tx-secondary border-br-light hover:border-primary'
                                            "
                                            @click="handleFrequency(item, 0)">
                                            {{ item }}天
                                        </div>
                                        <div
                                            class="px-5 py-2 rounded-xl cursor-pointer text-sm font-medium transition-all border"
                                            :class="
                                                currentFrequency == 5
                                                    ? 'bg-primary text-white border-primary shadow-light'
                                                    : 'bg-white text-tx-secondary border-br-light hover:border-primary'
                                            "
                                            @click="currentFrequency = 5">
                                            自定义日期
                                        </div>
                                    </div>
                                    <div v-if="currentFrequency == 5" class="mt-4">
                                        <ElDatePicker
                                            v-model="formData.custom_date"
                                            class="!w-full custom-date-picker"
                                            placeholder="请选择日期"
                                            type="dates"
                                            value-format="YYYY-MM-DD"
                                            :disabled-date="getDisabledTaskDate" />
                                    </div>
                                </div>

                                <div class="pt-4 border-t border-dashed border-br-light">
                                    <div class="text-sm font-medium text-tx-regular mb-4">每日执行时段</div>
                                    <template v-if="formData.task_exec_type === 1">
                                        <div
                                            class="flex items-center justify-between h-16 px-4 bg-green-50 border border-green-200 rounded-xl">
                                            <span class="text-sm font-medium text-green-700">今日发布时间</span>
                                            <div
                                                class="px-4 py-2 rounded-full bg-green-100 text-green-600 font-medium text-sm">
                                                立即执行
                                            </div>
                                        </div>
                                    </template>
                                    <template v-else>
                                        <ElTimePicker
                                            v-model="formData.time_config"
                                            type="time"
                                            is-range
                                            range-separator="至"
                                            start-placeholder="开始"
                                            end-placeholder="结束"
                                            format="HH:mm"
                                            value-format="HH:mm"
                                            class="!w-full custom-time-picker"
                                            :show-arrow="false" />
                                    </template>
                                </div>
                            </div>
                        </div>

                        <div v-if="taskErrorMsg" class="bg-red-50 border border-red-200 rounded-2xl p-6">
                            <div class="flex items-center gap-2 text-red-600 mb-2">
                                <Icon name="el-icon-WarningFilled" :size="16" />
                                <span class="font-medium">任务冲突</span>
                            </div>
                            <div class="text-red-700 text-sm">{{ taskErrorMsg }}</div>
                        </div>
                    </div>
                </div>
            </ElScrollbar>
        </div>
    </div>
    <ai-add-keyword
        v-if="isAddKeywordGen"
        ref="aiAddKeywordRef"
        :type="2"
        :scene="TokensSceneEnum.DY_COMMENT_LEADS_AI_CLUE"
        title="AI添加视频搜索词"
        @close="isAddKeywordGen = false"
        @success="handleAddKeywordSuccess" />
    <task-conflict-pop
        v-if="showTaskConflictDialog"
        ref="taskConflictPopRef"
        :messages="taskConflictMessages.messages"
        :errors="taskConflictMessages.errors"
        @close="showTaskConflictDialog = false"
        @confirm="handleConfirmCreateTask" />
</template>

<script setup lang="ts">
import { createDyCommentLeadsTask, getDyCommentLeadsHistory } from "@/api/customer";
import { checkTaskPublishTime } from "@/api/device";
import dayjs from "dayjs";
import { useCreateTask } from "@/pages/app/customer/_hooks/useCreateTask";
import AiAddKeyword from "../../create_task/_components/ai-add-keyword.vue";
import TaskConflictPop from "@/pages/app/_components/task-conflict-pop.vue";
import { TokensSceneEnum } from "@/enums/appEnums";
import { useAppStore } from "@/stores/app";
import { DEFAULT_REMARK_LIST } from "../../create_douyin_task/_enums";

const ADD_RULE_OPTIONS = [
    { value: "all", label: "全部方式" },
    { value: "phone", label: "仅手机号" },
    { value: "wechat", label: "仅微信号" },
    { value: "phone_first", label: "手机号优先" },
];

const emit = defineEmits(["back"]);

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
    wechat_id: [] as string[],
    add_number: 15,
    add_interval_time: 10,
    add_remark_enable: friendAddEnabled.value ? 1 : 0,
    remarks: [...DEFAULT_REMARK_LIST],
    device_codes: [] as string[],
    task_frep: 1,
    custom_date: [] as string[],
    time_config: [dayjs().format("HH:mm"), dayjs().add(30, "minute").format("HH:mm")] as string[],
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

const taskExecTypeOptions = [
    { icon: "el-icon-VideoPlay", label: "立即执行", value: 1 },
    { icon: "el-icon-Clock", label: "定时执行", value: 0 },
];

const getDisabledTaskDate = (time: Date) => time.getTime() < dayjs().startOf("day").valueOf();

const { deviceOptions, currentFrequency, handleFrequency, checkTimeConfig } = useCreateTask(formData);

const isAddKeywordGen = ref(false);
const aiAddKeywordRef = shallowRef<InstanceType<typeof AiAddKeyword>>();
const keywordTarget = ref<"search" | "match">("search");

const currentList = (target: "search" | "match") =>
    target === "search" ? formData.search_keywords : formData.match_keywords;

const handleAddKeyword = async (target: "search" | "match", type: "ai" | "manual") => {
    keywordTarget.value = target;
    if (type === "ai") {
        isAddKeywordGen.value = true;
        await nextTick();
        aiAddKeywordRef.value?.open();
        return;
    }
    if (target === "search") currentList(target).unshift("");
    else currentList(target).push("");
};

const handleAddKeywordSuccess = (keywords: string[]) => {
    const list = currentList(keywordTarget.value);
    for (let i = list.length - 1; i >= 0; i--) {
        if (!list[i].trim()) list.splice(i, 1);
    }
    const exist = new Set(list.map((item) => item.trim()));
    list.unshift(...keywords.filter((item) => item.trim() && !exist.has(item.trim())));
};

const handleKeywordDelete = (target: "search" | "match", index: number) => {
    currentList(target).splice(index, 1);
};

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

const handleClearKeywords = async (target: "search" | "match") => {
    const list = currentList(target);
    const count = trimmed(list).length;
    if (!count) return;
    try {
        await ElMessageBox.confirm(`清空全部 ${count} 条？`, "提示", {
            type: "warning",
            confirmButtonText: "清空",
            cancelButtonText: "取消",
        });
        list.splice(0, list.length, "");
        if (target === "search") searchExpanded.value = false;
        else matchExpanded.value = false;
    } catch {
        // 取消
    }
};

const handleExecuteMinuteChange = (delta: number) => {
    const next = Number(formData.minutes) + delta;
    if (next >= 1) formData.minutes = next;
};

const historySearchSnapshot = ref<string[]>([]);
const historyMatchSnapshot = ref<string[]>([]);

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
        // 历史拉取失败不挡住建任务
    }
    if (!formData.search_keywords.length) formData.search_keywords.push("");
    if (!formData.match_keywords.length) formData.match_keywords.push("");
};

onMounted(queryHistory);

const trimmed = (list: string[]) => list.map((item) => item.trim()).filter(Boolean);

const buildRemovedKeywords = (snapshot: string[], current: string[]) => {
    const keep = new Set(current);
    return snapshot.filter((item) => !keep.has(item));
};

const buildPayload = () => {
    const searchKeywords = trimmed(formData.search_keywords);
    const matchKeywords = trimmed(formData.match_keywords);
    return {
        name: formData.name,
        device_codes: formData.device_codes,
        industry: searchKeywords,
        filter: matchKeywords,
        contact_phone: formData.contact_phone,
        contact_wechat: formData.contact_wechat,
        send_num: formData.send_num,
        add_type: friendAddEnabled.value ? formData.add_type : 0,
        add_rule: formData.add_rule,
        wechat_id: formData.wechat_id,
        add_number: formData.add_number,
        add_interval_time: formData.add_interval_time,
        add_remark_enable: formData.add_type === 1 ? formData.add_remark_enable : 0,
        remarks: formData.remarks.map((item) => item.trim()).filter(Boolean),
        task_exec_type: formData.task_exec_type,
        minutes: formData.minutes,
        time_config:
            formData.task_exec_type === 1
                ? formData.time_config
                : [`${formData.time_config[0]}-${formData.time_config[1]}`],
        task_date: formData.custom_date,
        task_frep: formData.task_frep,
        task_ids: formData.task_ids,
        removed_search_keywords: buildRemovedKeywords(historySearchSnapshot.value, searchKeywords),
        removed_match_keywords: buildRemovedKeywords(historyMatchSnapshot.value, matchKeywords),
    };
};

const taskErrorMsg = ref("");
const showTaskConflictDialog = ref(false);
const taskConflictMessages = reactive<{ messages: string[]; errors: any[] }>({ messages: [], errors: [] });
const taskConflictPopRef = shallowRef<InstanceType<typeof TaskConflictPop>>();

const executeCreateTask = async () => {
    try {
        await createDyCommentLeadsTask(buildPayload());
        feedback.msgSuccess("创建成功");
        emit("back");
    } catch (error: any) {
        const message = typeof error === "string" ? error : error?.message || "创建失败";
        if (message.includes("24小时自动执行任务")) {
            feedback.msgError("您已开启24小时自动执行任务，无法创建手动任务，如需手动创建任务，请先关闭24小时托管。");
            return;
        }
        taskErrorMsg.value = message;
        feedback.msgError(message);
    }
};

const handleConfirmCreateTask = async () => {
    showTaskConflictDialog.value = false;
    await executeCreateTask();
};

const { lockFn, isLock } = useLockFn(async () => {
    if (!formData.name.trim()) {
        feedback.msgWarning("请输入任务名称");
        return;
    }
    if (formData.device_codes.length === 0) {
        feedback.msgWarning("请选择执行设备");
        return;
    }
    if (trimmed(formData.search_keywords).length === 0) {
        feedback.msgWarning("请填写视频搜索词");
        return;
    }
    if (trimmed(formData.match_keywords).length === 0) {
        feedback.msgWarning("请填写评论匹配词");
        return;
    }
    if (!formData.contact_phone && !formData.contact_wechat) {
        feedback.msgWarning("请至少选择提取手机号或微信号");
        return;
    }
    if (formData.add_type === 1 && !friendAddEnabled.value) {
        formData.add_type = 0;
        formData.add_remark_enable = 0;
        feedback.msgWarning("后台已关闭自动加好友，本次仅创建获客任务");
    }
    if (formData.add_type === 1 && formData.wechat_id.length === 0) {
        feedback.msgWarning("请选择加微微信");
        return;
    }
    if (
        formData.add_type === 1 &&
        formData.add_remark_enable === 1 &&
        formData.remarks.filter((item) => item.trim()).length === 0
    ) {
        feedback.msgWarning("请填写加好友备注内容");
        return;
    }
    if (formData.task_exec_type === 0) {
        if (currentFrequency.value == 5 && formData.custom_date.length === 0) {
            feedback.msgWarning("请选择自定义日期");
            return;
        }
        if (!checkTimeConfig()) return;
    }

    if (formData.task_exec_type === 1) {
        try {
            const {
                messages,
                task_ids,
                errors: rawErrors,
            } = await checkTaskPublishTime({
                device_codes: formData.device_codes,
                minutes: formData.minutes,
            });
            if ((messages && messages.length > 0) || (rawErrors && rawErrors.length > 0)) {
                taskConflictMessages.messages = messages;
                taskConflictMessages.errors = rawErrors;
                formData.task_ids = task_ids;
                showTaskConflictDialog.value = true;
                await nextTick();
                taskConflictPopRef.value?.open();
                return;
            }
        } catch (error: any) {
            taskErrorMsg.value = error;
            feedback.msgError(error);
            return;
        }
    }

    await executeCreateTask();
});
</script>

<style scoped lang="scss">
:deep(.el-form-item) {
    @apply mb-1;
}

:deep(.custom-input),
:deep(.custom-select),
:deep(.custom-date-picker) {
    .el-input__wrapper {
        @apply rounded-xl bg-slate-50 border-[none] shadow-[none] h-12 px-4 transition-all;
        &:hover {
            @apply bg-slate-100;
        }
        &.is-focus {
            @apply bg-white shadow-[0_0_0_2px_#0065fb];
        }
    }
}

:deep(.custom-time-picker) {
    @apply bg-slate-50;
}
</style>

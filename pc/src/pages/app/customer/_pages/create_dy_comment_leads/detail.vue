<template>
    <div class="h-full flex flex-col rounded-[20px] bg-white w-full min-w-[1000px] border border-br overflow-hidden">
        <div class="px-8 py-5 border-b border-br-extra-light flex items-center justify-between bg-white">
            <div
                class="flex items-center gap-2 cursor-pointer group hover:text-primary transition-colors"
                @click="emit('back')">
                <div class="w-8 h-8 rounded-full bg-gray-50 flex items-center justify-center group-hover:bg-blue-50">
                    <span class="text-tx-regular group-hover:text-primary leading-[0]">
                        <Icon name="el-icon-ArrowLeft"></Icon>
                    </span>
                </div>
                <div class="text-base font-black text-gray-950">任务详情线索</div>
            </div>

            <div class="flex items-center gap-3" v-if="pager.count > 0">
                <export-data :params="queryParams" :fetch-fun="getDyCommentLeadsTaskClue" :export-fun="getDyCommentLeadsTaskClue">
                    <template #trigger>
                        <ElButton type="primary" class="!rounded-full !h-10 px-6 font-medium shadow-light">
                            <Icon name="el-icon-Download"></Icon>
                            <span class="ml-1">导出线索</span>
                        </ElButton>
                    </template>
                </export-data>
            </div>
        </div>

        <div class="px-8 py-6 bg-[#f9f9f9]/30">
            <div class="grid grid-cols-1 gap-y-4 text-sm">
                <div class="flex items-start">
                    <span class="w-24 text-tx-secondary font-medium">执行设备：</span>
                    <div class="flex flex-wrap gap-2 flex-1">
                        <span
                            class="px-3 py-1 rounded-lg bg-white border border-br-light text-tx-regular text-xs font-medium shadow-sm"
                            v-for="item in detail?.binds"
                            :key="item.device_code"
                            >{{ item.device_code }}</span
                        >
                    </div>
                </div>

                <div class="flex items-start border-t border-dashed border-br-light pt-4">
                    <span class="w-24 text-tx-secondary font-medium">视频搜索词({{ searchKeywords.length }})：</span>
                    <div class="flex-1 flex flex-wrap gap-1.5">
                        <span
                            v-for="kw in searchKeywords"
                            :key="kw"
                            class="text-primary bg-blue-50 px-2 py-0.5 rounded text-xs font-medium border border-blue-100">
                            {{ kw }}
                        </span>
                    </div>
                </div>

                <div class="flex items-start">
                    <span class="w-24 text-tx-secondary font-medium">评论匹配词({{ matchKeywords.length }})：</span>
                    <div class="flex-1 flex flex-wrap gap-1.5">
                        <span
                            v-for="kw in matchKeywords"
                            :key="kw"
                            class="text-primary bg-blue-50 px-2 py-0.5 rounded text-xs font-medium border border-blue-100">
                            {{ kw }}
                        </span>
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-4 p-4 bg-white rounded-xl border border-br-extra-light">
                    <div class="flex flex-col gap-1">
                        <span class="text-[11px] text-tx-placeholder uppercase font-black">提取手机号</span>
                        <span
                            :class="contactPhone ? 'text-green-600' : 'text-tx-placeholder'"
                            class="font-medium">
                            {{ contactPhone ? "● 已开启" : "○ 已关闭" }}
                        </span>
                    </div>
                    <div class="flex flex-col gap-1">
                        <span class="text-[11px] text-tx-placeholder uppercase font-black">提取微信号</span>
                        <span
                            :class="contactWechat ? 'text-green-600' : 'text-tx-placeholder'"
                            class="font-medium">
                            {{ contactWechat ? "● 已开启" : "○ 已关闭" }}
                        </span>
                    </div>
                </div>
            </div>
        </div>

        <div class="grow min-h-0 flex flex-col px-4">
            <ElTable height="100%" :data="pager.lists" v-loading="pager.loading">
                <ElTableColumn label="账号" min-width="180" fixed="left">
                    <template #default="{ row }">
                        <div class="min-w-0">
                            <div class="text-sm font-medium text-gray-950 line-clamp-1">
                                {{ row.nickname || "-" }}
                            </div>
                            <div class="text-xs text-tx-placeholder line-clamp-1">{{ row.dy_id || "-" }}</div>
                        </div>
                    </template>
                </ElTableColumn>

                <ElTableColumn prop="search_keyword" label="视频搜索词" min-width="110">
                    <template #default="{ row }">
                        <span
                            class="px-2 py-0.5 bg-gray-50 rounded text-tx-secondary text-xs border border-br-extra-light"
                            >{{ row.search_keyword || row.exec_keyword || "-" }}</span
                        >
                    </template>
                </ElTableColumn>

                <ElTableColumn prop="filter_keyword" label="评论匹配词" min-width="110">
                    <template #default="{ row }">
                        <span
                            class="px-2 py-0.5 bg-gray-50 rounded text-tx-secondary text-xs border border-br-extra-light"
                            >{{ row.filter_keyword || "-" }}</span
                        >
                    </template>
                </ElTableColumn>

                <ElTableColumn prop="comment_content" label="命中评论" min-width="180">
                    <template #default="{ row }">
                        <span class="text-xs text-tx-secondary line-clamp-2">{{ row.comment_content || "-" }}</span>
                    </template>
                </ElTableColumn>

                <ElTableColumn prop="reg_content" label="提取信息" min-width="160">
                    <template #default="{ row }">
                        <span class="text-primary font-medium">{{ row.reg_content || "-" }}</span>
                    </template>
                </ElTableColumn>

                <ElTableColumn label="采集结果" min-width="110">
                    <template #default="{ row }">
                        <div class="status-indicator" :class="getResultClass(row.result)">
                            <span class="dot"></span>
                            {{ row.result_name || "-" }}
                        </div>
                    </template>
                </ElTableColumn>

                <ElTableColumn
                    prop="create_time_str"
                    label="采集时间"
                    width="160"
                    class-name="text-tx-placeholder text-xs">
                    <template #default="{ row }">
                        {{ row.create_time_str || row.create_time || "-" }}
                    </template>
                </ElTableColumn>

                <template #empty>
                    <div class="py-20 flex flex-col items-center">
                        <ElEmpty description="暂无抓取到的线索数据" :image-size="120"></ElEmpty>
                    </div>
                </template>
            </ElTable>
        </div>

        <div class="shrink-0 h-[72px] px-8 flex items-center justify-between">
            <div class="text-xs font-medium text-[#CBD5E1]">共计 {{ pager.count }} 条线索数据</div>
            <pagination v-model="pager" layout="prev, pager, next" @change="getLists"></pagination>
        </div>
    </div>
</template>

<script setup lang="ts">
import { getDyCommentLeadsTaskDetail, getDyCommentLeadsTaskClue } from "~/api/customer";

const emit = defineEmits<{
    (e: "back"): void;
}>();

const query = searchQueryToObject();

const detail = ref<any>({});

const toKeywordList = (raw: any): string[] => {
    if (Array.isArray(raw)) return raw.filter(Boolean);
    if (typeof raw === "string" && raw) {
        try {
            const parsed = JSON.parse(raw);
            return Array.isArray(parsed) ? parsed.filter(Boolean) : [];
        } catch {
            return [];
        }
    }
    return [];
};

const searchKeywords = computed(() => toKeywordList(detail.value?.keywords ?? detail.value?.industry));
const matchKeywords = computed(() => toKeywordList(detail.value?.match_keywords ?? detail.value?.filter));
const contactPhone = computed(() => Number(detail.value?.ip_address?.contact_phone ?? 1) === 1);
const contactWechat = computed(() => Number(detail.value?.ip_address?.contact_wechat ?? 1) === 1);

const getResultClass = (result: number) => {
    if (result === 1) return "valid";
    if (result === 5) return "partial";
    return "";
};

const queryParams = reactive({
    task_id: query.id,
});

const { pager, getLists } = usePaging({
    fetchFun: getDyCommentLeadsTaskClue,
    params: queryParams,
});

const getDetail = async () => {
    try {
        const data = await getDyCommentLeadsTaskDetail({ id: query.id });
        detail.value = data;
    } catch (error) {
        detail.value = { binds: [] };
    }
};

const init = async () => {
    await getDetail();
    await getLists();
};

onMounted(init);
</script>
<style lang="scss" scoped>
.status-indicator {
    @apply inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-xs font-medium;
    .dot {
        @apply w-1.5 h-1.5 rounded-full;
    }

    &.valid {
        @apply bg-green-50 text-green-600;
        .dot {
            @apply bg-green-500;
        }
    }
    &.partial {
        @apply bg-blue-50 text-primary;
        .dot {
            @apply bg-primary;
        }
    }
}
</style>

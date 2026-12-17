<template>
    <view class="h-screen flex flex-col bg-[#F5F7FB]">
        <view class="shrink-0 bg-white">
            <u-navbar
                title="采集号码"
                title-bold
                title-color="#1E293B"
                back-icon-color="#1E293B"
                :border-bottom="false"
                :background="{ background: '#FFFFFF' }"
                :is-fixed="false" />
        </view>

        <view class="grow min-h-0">
            <z-paging
                ref="pagingRef"
                v-model="contacts"
                :fixed="false"
                :default-page-size="20"
                :safe-area-inset-bottom="true"
                :empty-view-center="false"
                :auto-scroll-to-top-when-reload="false"
                loading-more-no-more-text="没有更多了"
                @query="queryContactList">
                <view class="mx-[28rpx] mt-[20rpx] flex h-[80rpx] items-center rounded-[20rpx] bg-white px-[24rpx]">
                    <u-icon name="search" size="28" color="#637187" />
                    <input
                        v-model="keyword"
                        class="ml-[12rpx] h-full min-w-0 flex-1 text-[26rpx] text-[#1D2B41]"
                        confirm-type="search"
                        placeholder="搜索手机号或微信号"
                        placeholder-style="color: #8A97A8"
                        @input="handleKeywordInput"
                        @confirm="handleSearch" />
                    <view
                        v-if="keyword"
                        class="clear-search"
                        role="button"
                        aria-label="清除搜索"
                        hover-class="opacity-60"
                        @click.stop="clearSearch">
                        <u-icon name="close-circle-fill" size="32" color="#8A97A8" />
                    </view>
                </view>
                <text class="mx-[40rpx] mt-[16rpx] mb-[20rpx] block text-[22rpx] leading-[32rpx] text-[#617087]">
                    来自采集加微，复制后可直接粘贴
                </text>

                <view class="mx-[28rpx]">
                    <view v-if="listLoading" class="overflow-hidden rounded-[30rpx] bg-white">
                        <view v-for="item in 4" :key="item" class="skeleton-row">
                            <view class="min-w-0 flex-1">
                                <view class="skeleton-block mb-[14rpx] h-[22rpx] w-[88rpx]"></view>
                                <view class="skeleton-block mb-[12rpx] h-[36rpx] w-[240rpx]"></view>
                                <view class="skeleton-block h-[22rpx] w-[180rpx]"></view>
                            </view>
                            <view class="skeleton-block h-[32rpx] w-[72rpx]"></view>
                        </view>
                    </view>
                    <view v-else-if="contacts.length" class="overflow-hidden rounded-[30rpx] bg-white">
                        <view v-for="(item, index) in contacts" :key="item.id">
                            <view v-if="index" class="h-[12rpx] bg-[#F5F7FB]"></view>
                            <view class="contact-row">
                                <view class="min-w-0 flex-1">
                                    <text class="contact-kind">{{ item.kindLabel }}</text>
                                    <text class="contact-value">{{ item.value }}</text>
                                    <text v-if="item.meta" class="contact-meta">{{ item.meta }}</text>
                                </view>
                                <view
                                    class="copy-btn"
                                    :class="{ 'copy-btn-done': copiedId === item.id }"
                                    role="button"
                                    :aria-label="`复制${item.kindLabel} ${item.value}`"
                                    hover-class="opacity-60"
                                    @click="handleCopy(item)">
                                    <text>{{ copiedId === item.id ? "已复制" : "复制" }}</text>
                                </view>
                            </view>
                        </view>
                    </view>
                </view>

                <template #empty="{ isLoadFailed }">
                    <view v-if="!listLoading" class="mx-[28rpx] mb-[48rpx] rounded-[30rpx] bg-white">
                        <leads-empty
                            :text="emptyTitle(isLoadFailed)"
                            :description="emptyDescription(isLoadFailed)" />
                        <view v-if="isLoadFailed || appliedKeyword" class="flex justify-center pb-[32rpx]">
                            <view
                                class="flex min-h-[88rpx] items-center justify-center px-[32rpx] text-xs text-primary"
                                role="button"
                                @click="isLoadFailed ? pagingRef?.reload() : clearSearch()">
                                {{ isLoadFailed ? "重新加载" : "查看全部号码" }}
                            </view>
                        </view>
                    </view>
                </template>
            </z-paging>
        </view>
    </view>
</template>

<script setup lang="ts">
import { getCollectedContactLists } from "@/api/app";
import LeadsEmpty from "./components/leads-empty.vue";

interface CollectedContact {
    id: string;
    value: string;
    kindLabel: string;
    meta: string;
}

const PHONE_PATTERN = /^1[3-9]\d{9}$/;
const CHANNEL_LABEL: Record<number, string> = {
    1: "视频号",
    2: "微信",
    3: "小红书",
    4: "抖音",
    5: "快手",
};
const EXEC_TYPE_LABEL: Record<number, string> = {
    1: "私信聊天",
    2: "自动爬取",
    3: "自动私信",
};

const contacts = ref<CollectedContact[]>([]);
const keyword = ref("");
const appliedKeyword = ref("");
const listLoading = ref(true);
const copiedId = ref("");
const pagingRef = shallowRef();
let searchTimer: ReturnType<typeof setTimeout> | undefined;
let copiedTimer: ReturnType<typeof setTimeout> | undefined;
let requestId = 0;
let scanPage = 1;
let scanTotal = Number.POSITIVE_INFINITY;
let scanDone = false;
let matchBuffer: CollectedContact[] = [];

const emptyTitle = (isLoadFailed: boolean) => {
    if (isLoadFailed) return "采集号码加载失败";
    return appliedKeyword.value ? "没有找到这个号码" : "暂时没有可复制的号码";
};

const emptyDescription = (isLoadFailed: boolean) => {
    if (isLoadFailed) return "请检查网络后重试。";
    if (appliedKeyword.value) return "换一个号码再搜，或清空搜索查看全部。";
    return "这些号码来自 PC 端采集加微。有新的采集记录后，会显示在这里。";
};

const handleKeywordInput = () => {
    if (searchTimer) clearTimeout(searchTimer);
    searchTimer = setTimeout(handleSearch, 300);
};

const handleSearch = () => {
    if (searchTimer) clearTimeout(searchTimer);
    const nextKeyword = keyword.value.trim();
    if (nextKeyword === appliedKeyword.value && contacts.value.length) return;
    appliedKeyword.value = nextKeyword;
    listLoading.value = true;
    pagingRef.value?.reload();
};

const clearSearch = () => {
    keyword.value = "";
    appliedKeyword.value = "";
    listLoading.value = true;
    pagingRef.value?.reload();
};

const queryContactList = async (pageNo: number, pageSize: number) => {
    const keyword = appliedKeyword.value;
    const currentRequest = ++requestId;
    try {
        if (keyword) {
            const matched = await fetchMatchedPage(keyword, pageNo, pageSize, currentRequest);
            if (matched === null) return;
            pagingRef.value?.complete(matched);
            return;
        }

        const data = await getCollectedContactLists({
            page_no: pageNo,
            page_size: pageSize,
            only_contact: 1,
        });
        if (currentRequest !== requestId) return;
        const lists = Array.isArray(data?.lists) ? data.lists : [];
        const count = Number(data?.count);
        const contactsPage = lists.map(normalizeContact).filter((item: CollectedContact) => item.value);
        if (Number.isFinite(count)) {
            pagingRef.value?.completeByTotal(contactsPage, count);
        } else {
            pagingRef.value?.complete(contactsPage);
        }
    } catch (error) {
        if (currentRequest !== requestId) return;
        pagingRef.value?.complete(false);
    } finally {
        if (currentRequest === requestId && pageNo === 1) listLoading.value = false;
    }
};

async function fetchMatchedPage(keyword: string, pageNo: number, pageSize: number, currentRequest: number) {
    if (pageNo <= 1) {
        scanPage = 1;
        scanTotal = Number.POSITIVE_INFINITY;
        scanDone = false;
        matchBuffer = [];
    }

    const needle = keyword.toLowerCase();
    const batchSize = 200;

    while (matchBuffer.length < pageSize && !scanDone && scanPage <= 200) {
        const data = await getCollectedContactLists({
            page_no: scanPage,
            page_size: batchSize,
            only_contact: 1,
            keyword,
        });
        if (currentRequest !== requestId) return null;
        const lists = Array.isArray(data?.lists) ? data.lists : [];
        const count = Number(data?.count);
        if (Number.isFinite(count)) scanTotal = count;
        lists.forEach((item: Record<string, any>) => {
            const contact = normalizeContact(item);
            if (contact.value && contact.value.toLowerCase().includes(needle)) matchBuffer.push(contact);
        });
        const reachedEnd = lists.length < batchSize || scanPage * batchSize >= scanTotal;
        scanPage += 1;
        if (reachedEnd) scanDone = true;
    }

    return matchBuffer.splice(0, pageSize);
}

const handleCopy = (item: CollectedContact) => {
    uni.setClipboardData({
        data: item.value,
        success() {
            copiedId.value = item.id;
            if (copiedTimer) clearTimeout(copiedTimer);
            copiedTimer = setTimeout(() => {
                if (copiedId.value === item.id) copiedId.value = "";
            }, 2000);
            uni.showToast({ title: "复制成功", icon: "success", duration: 2000 });
        },
        fail() {
            uni.showToast({ title: "复制失败", icon: "none", duration: 2000 });
        },
    });
};

function normalizeContact(data: Record<string, any>): CollectedContact {
    const value = String(data.reg_wechat || "").trim();
    const time = formatContactTime(data.create_time);
    return {
        id: String(data.id || value),
        value,
        kindLabel: PHONE_PATTERN.test(value) ? "手机号" : "微信号",
        meta: [leadSourceName(data), time].filter(Boolean).join(" · "),
    };
}

function leadSourceName(data: Record<string, any>) {
    if (toTaskId(data.crawling_task_id) > 0) return "视频号获客";
    if (toTaskId(data.dy_search_task_id) > 0) return "抖音搜寻获客";
    if (toTaskId(data.dy_comment_leads_task_id) > 0) return "抖音评论区获客";
    const channel = CHANNEL_LABEL[Number(data.channel)] || readableChannel(data.channel_name);
    const execType = EXEC_TYPE_LABEL[Number(data.exec_type)] || "";
    if (channel && execType) return `${channel}·${execType}`;
    return channel || execType;
}

function toTaskId(value: unknown) {
    const id = Number(value);
    return Number.isFinite(id) ? id : 0;
}

function readableChannel(value: unknown) {
    const text = String(value || "").trim();
    if (!text || text === "/" || text === "-") return "";
    return text;
}

function formatContactTime(value: unknown) {
    if (value === null || value === undefined || value === "") return "";
    const text = String(value).trim();
    if (/^\d+$/.test(text)) {
        const raw = Number(text);
        if (!raw) return "";
        const date = new Date(raw < 1e12 ? raw * 1000 : raw);
        if (Number.isNaN(date.getTime())) return "";
        const year = date.getFullYear();
        const month = String(date.getMonth() + 1).padStart(2, "0");
        const day = String(date.getDate()).padStart(2, "0");
        const hour = String(date.getHours()).padStart(2, "0");
        const minute = String(date.getMinutes()).padStart(2, "0");
        return `${year}-${month}-${day} ${hour}:${minute}`;
    }
    if (/^\d{4}-\d{2}-\d{2}/.test(text)) return text.slice(0, 16);
    return text;
}

onUnmounted(() => {
    if (searchTimer) clearTimeout(searchTimer);
    if (copiedTimer) clearTimeout(copiedTimer);
});
</script>

<style scoped lang="scss">
.contact-row {
    @apply flex items-center gap-[20rpx] px-[32rpx] py-[28rpx];
}

.contact-kind {
    @apply block text-[22rpx] leading-[32rpx] text-[#637187];
}

.contact-value {
    @apply mt-[6rpx] block break-all text-[32rpx] font-semibold leading-[44rpx] text-[#1D2B41];
    font-variant-numeric: tabular-nums;
}

.contact-meta {
    @apply mt-[8rpx] block text-[22rpx] leading-[32rpx] text-[#637187];
}

.copy-btn {
    @apply flex h-[88rpx] min-w-[120rpx] shrink-0 items-center justify-center px-[8rpx] text-[26rpx] font-medium text-primary;
}

.copy-btn-done {
    @apply text-[#00B578];
}

.clear-search {
    @apply ml-[12rpx] flex h-[80rpx] w-[64rpx] shrink-0 items-center justify-center;
}

.skeleton-row {
    @apply flex items-center gap-[20rpx] px-[32rpx] py-[28rpx];
}

.skeleton-row + .skeleton-row {
    @apply border-[0] border-t-[12rpx] border-solid border-[#F4F7FA];
}

.skeleton-block {
    @apply rounded-[12rpx];
    background: linear-gradient(90deg, #edf1f7 25%, #f6f8fb 50%, #edf1f7 75%);
    background-size: 200% 100%;
    animation: skeleton-loading 1.5s ease-in-out infinite;
}

@media (prefers-reduced-motion: reduce) {
    .skeleton-block {
        animation: none;
    }
}

@keyframes skeleton-loading {
    0% {
        background-position: 200% 0;
    }

    100% {
        background-position: -200% 0;
    }
}
</style>

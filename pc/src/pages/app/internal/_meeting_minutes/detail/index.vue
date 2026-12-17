<template>
    <div class="h-full flex min-w-[1200px] relative">
        <div class="h-full flex flex-col basis-[42%] min-w-[468px] bg-[#f7f8fc]">
            <div class="text-lg font-medium mx-6 mt-6">语音转文字</div>
            <div class="grow min-h-0 flex flex-col">
                <template v-if="!loading">
                    <div class="grow min-h-0 my-8 relative">
                        <ElScrollbar
                            v-if="getContentList.length > 0"
                            ref="scrollbarContentRef"
                            @scroll="handleContentScroll">
                            <div class="px-6 pb-6">
                                <div class="flex flex-col gap-y-6">
                                    <div ref="contentItemRef" v-for="(item, index) in getContentList">
                                        <div class="flex gap-4 items-center">
                                            <img
                                                class="w-6 h-6 rounded-full object-cover"
                                                :src="avatarList[item.SpeakerId - 1]" />
                                            <div class="flex gap-2 text-[#7F7F94] text-xs">
                                                <span>发言人{{ item.SpeakerId }}</span>
                                                <span>{{ getParagraphBeginTime(item.Words) }}</span>
                                            </div>
                                        </div>
                                        <div
                                            class="cursor-pointer py-4 px-6 bg-white rounded-lg mt-[10px] leading-[24px] text-[#585A73] hover:shadow-[0_0_0_2px_rgba(35,83,244,.4)]"
                                            :class="item.class"
                                            ref="paragraphRef"
                                            @click="handleParagraphClick(item.Words)">
                                            <span v-for="(word, wordIndex) in item.Words" :class="word.class">{{
                                                word.Text
                                            }}{{ needWordSpace(item.Words, wordIndex) ? " " : "" }}</span>
                                            <template v-if="detail.translation">
                                                <ElDivider class="!border-t-[#f0f0f0] !my-3" />
                                                <div class="break-all leading-[24px]">
                                                    <span v-for="word in getCurrentTranslationContent(index).Sentences">
                                                        <span>{{ word.Text }}</span>
                                                    </span>
                                                </div>
                                            </template>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </ElScrollbar>
                        <div v-else class="flex flex-col justify-center items-center h-full">
                            <img src="../_assets/images/empty.png" class="w-[100px] h-[100px]" />
                            <div class="text-[#27264da6] mt-4">这里空空如也~</div>
                        </div>
                        <div
                            class="absolute bottom-0 right-3 p-2 bg-[rgba(44,44,54,.8)] rounded-lg z-[888]"
                            v-if="disabledContentScroll && currentParagraphIndex > -1"
                            @click="positionContentScroll">
                            <Icon name="local-icon-crosshair" :size="20" color="#ffffff"></Icon>
                        </div>
                    </div>
                    <div class="h-[80px] flex-shrink-0">
                        <RecorderControl v-if="state.from === 'real-time' && !state.id" />
                        <AudioControl
                            ref="audioControlRef"
                            :music="detail.url"
                            :content-list="getSections"
                            @update-time="contentScroll"
                            v-if="state.id" />
                    </div>
                </template>
                <div class="grow min-h-0 flex flex-col justify-center items-center" v-else>
                    <Loader />
                </div>
            </div>
        </div>
        <div class="flex-1 flex flex-col py-6 bg-white">
            <div class="px-8">
                <ElTabs v-model="activeTypeTab">
                    <ElTabPane label="导读" name="1"></ElTabPane>
                    <ElTabPane label="脑图" name="2"></ElTabPane>
                    <ElTabPane label="笔记" name="3"></ElTabPane>
                </ElTabs>
            </div>
            <div class="grow min-h-0 px-8 overflow-hidden">
                <Lead v-if="activeTypeTab === '1'" :detail="detail" />
                <MindMap v-if="activeTypeTab === '2'" :detail="detail" />
                <Note v-if="activeTypeTab === '3'" v-model="detail.text" @update:model-value="handleNoteUpdate" />
            </div>
        </div>
        <div class="fixed right-4 top-[100px] z-[1001]" v-if="false">
            <ElButton type="primary" @click="openKnbBind">知识库训练</ElButton>
        </div>
    </div>
    <KnbBind ref="knbBindRef" v-if="showKnbBind" @close="showKnbBind = false" />
</template>

<script setup lang="ts">
import { meetingMinutesDetail, meetingMinutesEditText } from "@/api/meeting_minutes";
import { ElScrollbar } from "element-plus";
import { formatAudioTime } from "@/utils/util";
import { useAppStore } from "@/stores/app";
import { debounce } from "lodash-es";
import KnbBind from "@/components/knb-bind/index.vue";
import useHandleApi from "../_hooks/useHandleApi";
import Lead from "./_components/lead.vue";
import MindMap from "./_components/mind-map.vue";
import Note from "./_components/note.vue";
import AudioControl from "./_components/audio-control.vue";
import RecorderControl from "./_components/recorder-control.vue";

const route = useRoute();
const appStore = useAppStore();

const state = reactive<Record<string, any>>({
    id: "",
    from: "main" as "main" | "real-time",
});
const audioControlRef = ref<InstanceType<typeof AudioControl>>(null);

const detail = ref<Record<string, any>>({});
const activeTypeTab = ref("1");

const avatarList = computed(() => appStore.getMeetingConfig.avatars);

// 获取章节速览
const getSections = computed(() => {
    const { response } = detail.value;
    if (response) {
        return response.Result?.AutoChapters?.AutoChapters;
    }
});

const getContentList = computed(() => {
    const { response } = detail.value;
    const contentList = response?.Result?.Transcription?.Transcription?.Paragraphs;
    if (contentList && contentList.length > 0) {
        return contentList;
    }
    return [];
});

const { handleTrain } = useHandleApi();

// 获取翻译的内容
const getCurrentTranslationContent = (index: number) => {
    const { response } = detail.value;
    const translationContent = response?.Result?.Translation?.Translation?.Paragraphs;
    if (translationContent && translationContent.length > 0) {
        return translationContent[index];
    }
    return [];
};

const contentItemRef = ref<HTMLElement[]>([]);
const paragraphRef = ref<HTMLElement[]>([]);

const currentParagraphIndex = ref(-1);
const disabledContentScroll = ref(false);
const isProgrammaticScroll = ref(false);
const scrollbarContentRef = ref<InstanceType<typeof ElScrollbar>>(null);

const handleContentScroll = () => {
    if (isProgrammaticScroll.value) return;
    disabledContentScroll.value = true;
};

const contentScroll = (currentTime: number = 0) => {
    const contentList = getContentList.value;
    //@ts-ignore
    currentTime = parseInt(currentTime.toFixed(0));
    currentParagraphIndex.value = contentList.findIndex(
        (item: any) => currentTime >= item.Words[0].Start && currentTime <= item.Words[item.Words.length - 1].End
    );
    getContentList.value.forEach((item: any) => {
        item.class = "";
        item.Words.forEach((word: any) => {
            word.class = "";
        });
    });
    if (currentParagraphIndex.value !== -1) {
        const currentItem = getContentList.value[currentParagraphIndex.value];
        currentItem.class = "!bg-primary !text-[#ffffff99]";

        paragraphRef.value.forEach((dom, domIndex) => {
            const isCurrent = domIndex === currentParagraphIndex.value;
        });
        currentItem.Words.forEach((word: any, wordIndex: number) => {
            if (currentTime >= word.Start) {
                word.class = "!text-white";
            } else {
                word.class = "";
            }
        });
        const newParagraph = contentItemRef.value.filter((item, index) => index <= currentParagraphIndex.value);
        const { scrollTop, clientHeight } = scrollbarContentRef.value.wrapRef;
        const lastParagraph = newParagraph[newParagraph.length - 1];
        if (
            (lastParagraph.offsetTop + lastParagraph.clientHeight > scrollTop + clientHeight ||
                scrollTop > lastParagraph.offsetTop) &&
            !disabledContentScroll.value
        ) {
            setScrollTop(lastParagraph.offsetTop);
        }
    }
};

const positionContentScroll = () => {
    setScrollTop(contentItemRef.value[currentParagraphIndex.value].offsetTop);
    setTimeout(() => {
        disabledContentScroll.value = false;
    }, 20);
};

const setScrollTop = (scrollTop: number) => {
    isProgrammaticScroll.value = true;
    scrollbarContentRef.value.setScrollTop(scrollTop);
    setTimeout(() => {
        isProgrammaticScroll.value = false;
    }, 20);
};

// 获取段落开始时间
const getParagraphBeginTime = (words: any) => {
    if (words && words.length == 0) return "00:00";
    const beginTime = words[0].Start;
    return formatAudioTime(beginTime / 1000);
};

// 英文单词之间补空格（中文和标点之间不加）
const LATIN_END = /[A-Za-z0-9][.,;:!?'"’)\]]?$/;
const LATIN_START = /^["'‘“(\[]?[A-Za-z0-9]/;
const needWordSpace = (words: any[], index: number) => {
    if (index <= 0) return false;
    return (
        LATIN_END.test(String(words[index - 1]?.Text ?? "")) && LATIN_START.test(String(words[index]?.Text ?? ""))
    );
};

// 点击当前段落更新音频播放时间
const handleParagraphClick = (words: any) => {
    const beginTime = words[0].Start;
    audioControlRef.value?.seek(beginTime / 1000);
};

// 更新笔记 需要
const throttleNoteUpdate = debounce(async (value: string) => {
    try {
        await meetingMinutesEditText({
            id: state.id,
            text: value,
        });
        feedback.msgSuccess("更新笔记成功");
    } catch (error) {
        feedback.msgError("更新笔记失败");
    }
}, 2 * 1000);

const handleNoteUpdate = async (value: string) => {
    throttleNoteUpdate(value);
};

const knbBindRef = ref<InstanceType<typeof KnbBind>>(null);
const showKnbBind = ref(false);

const openKnbBind = () => {
    handleTrain(detail.value, async (result: any) => {
        showKnbBind.value = true;
        await nextTick();
        knbBindRef.value?.open();
        knbBindRef.value?.setFormData(result);
    });
};

const loading = ref(false);
const getDetail = async () => {
    try {
        loading.value = true;
        const res = await meetingMinutesDetail({
            id: state.id,
        });
        detail.value = res;
        route.meta.title = res.name;
        loading.value = false;
    } finally {
        loading.value = false;
    }
};

onMounted(() => {
    state.id = route.query.id;
    state.from = route.query.from;
    if (state.id) {
        getDetail();
    }
});

definePageMeta({
    layout: "base",
});
</script>

<style scoped lang="scss">
:deep(.el-tabs__nav-wrap) {
    &::after {
        display: none;
    }
    .el-tabs__item {
        font-size: 16px;
        color: #89899c;
        &.is-active {
            color: #000000;
            font-weight: bold;
        }
    }
}
</style>

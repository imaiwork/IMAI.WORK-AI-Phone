<template>
    <view class="min-h-screen bg-[#f6f7f9] px-[24rpx] py-[24rpx]">
        <view v-if="template" class="flex items-center gap-[20rpx] rounded-[16rpx] bg-white p-[24rpx]">
            <custom-mix-preview
                :preview="template.preview"
                :name="template.name"
                :titles="template.titles"
                :line-texts="titleLines"
                :horizontal="template.horizontal" />
            <view class="min-w-0 flex-1">
                <view class="text-[32rpx] font-bold">{{ template.name }}</view>
                <view class="mt-[12rpx] text-[24rpx] leading-[40rpx] text-[#6b7280]">
                    <view>画幅已锁定：{{ template.horizontal ? "横版" : "竖版" }} / {{ template.resolution }}</view>
                    <view>默认 {{ defaultLines }} 行，可以少填，也可以再加，最多 20 行</view>
                    <view>预览里的字是样式示例，成片只用你填写的标题</view>
                    <view>背景音乐：{{ template.has_bgm ? "使用模板曲目" : "不使用" }}</view>
                </view>
            </view>
        </view>
        <view class="mt-[24rpx] rounded-[16rpx] bg-white p-[24rpx]">
            <view class="mb-[16rpx] text-[28rpx] font-medium">背景视频</view>
            <view class="mb-[16rpx] overflow-hidden rounded-[16rpx] bg-[#f6f7f9]">
                <view class="flex items-center justify-between px-[24rpx] py-[22rpx]">
                    <view class="min-w-0 flex-1 pr-[20rpx]">
                        <view class="text-[28rpx] leading-[40rpx] text-[#111827]">口播阅读</view>
                        <view class="mt-[4rpx] text-[22rpx] leading-[32rpx] text-[#9ca3af]">{{
                            readTitles ? "读完标题即结束成片" : "按视频原时长播放，标题一直在"
                        }}</view>
                    </view>
                    <u-switch v-model="readTitles" size="42" active-color="#2F73F6" inactive-color="#E5E7EB" />
                </view>
                <view class="mx-[24rpx] h-[1rpx] bg-[#E5E7EB]" />
                <view class="flex items-center justify-between px-[24rpx] py-[22rpx]">
                    <view class="min-w-0 flex-1 pr-[20rpx]">
                        <view class="text-[28rpx] leading-[40rpx] text-[#111827]">视频原音</view>
                        <view class="mt-[4rpx] text-[22rpx] leading-[32rpx] text-[#9ca3af]">{{
                            keepOriginalAudio
                                ? readTitles
                                    ? "保留原声并压低，避免盖过口播"
                                    : "只保留视频原声，不叠配乐"
                                : "关闭后成片没有原视频声音"
                        }}</view>
                    </view>
                    <u-switch v-model="keepOriginalAudio" size="42" active-color="#2F73F6" inactive-color="#E5E7EB" />
                </view>
            </view>
            <view class="mb-[16rpx] text-[22rpx] leading-[34rpx] text-[#6b7280]">上传 1 条视频作为画面。</view>
            <file-upload v-model="materials" file-type="video" :limit="1" :file-extname="['mp4', 'mov']" />
        </view>
        <view class="mt-[24rpx] rounded-[16rpx] bg-white p-[24rpx]">
            <view class="mb-[12rpx] text-[28rpx] font-medium">标题</view>
            <view v-for="(text, index) in titleLines" :key="index" class="mb-[16rpx]">
                <view class="mb-[8rpx] flex items-center justify-between">
                    <text class="text-[24rpx] text-[#6b7280]">{{ index === 0 ? "主标题" : "副标题" }} · 第 {{ index + 1 }} 行</text>
                    <view class="flex items-center gap-[16rpx]">
                        <text class="text-[22rpx] text-[#9ca3af]">{{ formatVisualCount(titleLines[index] || "") }}/{{ index === 0 ? 12 : 15 }}</text>
                        <text
                            v-if="index > 0"
                            class="text-[24rpx] text-[#ef4444]"
                            @tap="removeLine(index)"
                            @click="removeLine(index)">
                            删除
                        </text>
                    </view>
                </view>
                <input
                    :value="titleLines[index]"
                    class="min-h-[72rpx] w-full rounded-[12rpx] bg-[#f6f7f9] px-[16rpx] py-[12rpx] text-[26rpx]"
                    :maxlength="60"
                    :placeholder="index === 0 ? '主标题，12 字内，英文可加空格分词' : '副标题，15 字内，英文可加空格分词'"
                    placeholder-class="title-line-placeholder"
                    placeholder-style="font-size: 22rpx; color: #9ca3af;"
                    @input="onTitleInput(index, $event)" />
            </view>
            <view v-if="titleLines.length < 20" class="text-[26rpx] text-primary" @click="titleLines.push('')">加一行</view>
            <button
                class="mt-[32rpx] rounded-[12rpx] bg-primary text-white"
                :loading="submitting"
                :disabled="submitting"
                type="button"
                @tap="handleSubmit"
                @click="handleSubmit">
                开始生成
            </button>
        </view>
    </view>
</template>

<script setup lang="ts">
import { computed, ref } from "vue"
import { onLoad } from "@dcloudio/uni-app"
import FileUpload from "@/components/file-upload/file-upload.vue"
import { createCustomMixVideo, getCustomMixTemplates } from "@/api/digital_human"
import CustomMixPreview from "@/ai_modules/digital_human_create/components/custom-mix-preview.vue"
import { clipToVisualWidth, formatVisualCount, keepTitleSlots, titleCountWidth } from "@/ai_modules/digital_human_create/utils/custom-mix-layout"

const template = ref<any>(null)
const materials = ref<any[]>([])
const titleLines = ref<string[]>([""])
const count = ref(1)
const keepOriginalAudio = ref(false)
const readTitles = ref(false)
const submitting = ref(false)

const sampleLines = (item: any) => {
    const laid = item?.preview?.titleLines
    if (Array.isArray(laid) && laid.length) {
        return laid.map((line: any) => String(line?.text || "")).filter(Boolean).slice(0, 20)
    }
    const titles = Array.isArray(item?.titles) ? item.titles : []
    const subs = titles.length > 1 ? [] : Array.isArray(item?.sub_titles) ? item.sub_titles : []
    const lines = [...titles, ...subs].map((text: any) => String(text || "").trim()).filter(Boolean)
    return lines.slice(0, 20)
}

const defaultLines = computed(() => Math.max(1, sampleLines(template.value).length || 1))

onLoad(async (query: any) => {
    const res: any = await getCustomMixTemplates()
    const lists = Array.isArray(res) ? res : res?.lists || []
    template.value = lists.find((item: any) => String(item.id) === String(query?.id)) || null
    const n = Math.max(1, sampleLines(template.value).length || 1)
    titleLines.value = Array.from({ length: n }, () => "")
    count.value = 1
    readTitles.value = Number(template.value?.read_titles) === 1
})

const removeLine = (index: number) => {
    if (index <= 0 || titleLines.value.length <= 1) return
    titleLines.value.splice(index, 1)
}

const onTitleInput = (index: number, event: any) => {
    const max = index === 0 ? 12 : 15
    const raw = String(event?.detail?.value ?? titleLines.value[index] ?? "")
    titleLines.value[index] = clipToVisualWidth(raw, max)
}

const notify = (title: string) => {
    uni.showToast({ title, icon: "none", duration: 2500 })
}

const handleSubmit = async () => {
    if (submitting.value) return
    const lines = keepTitleSlots(titleLines.value.map((item) => item.trim()))
    const urls = materials.value
        .map((item) => item?.url || item?.uri || item?.path || "")
        .map((item) => String(item).trim())
        .filter((item) => /^https?:\/\//i.test(item) || item.startsWith("uploads/") || item.includes("/"))
    if (!template.value) {
        notify("模板已下架")
        return
    }
    if (urls.length !== 1) {
        notify("请上传 1 条视频")
        return
    }
    if (!lines.some(Boolean)) {
        notify("请填写标题")
        return
    }
    if (lines.length > 20) {
        notify("标题最多 20 行")
        return
    }
    if (lines[0] && titleCountWidth(lines[0]) > 12.01) {
        notify("主标题最多 12 个字，英文按半角计，空格不占字数")
        return
    }
    if (lines.slice(1).some((item) => titleCountWidth(item) > 15.01)) {
        notify("副标题每一行最多 15 个字，英文按半角计，空格不占字数")
        return
    }
    submitting.value = true
    notify("正在提交…")
    try {
        await createCustomMixVideo({
            template_id: template.value.id,
            materials: urls,
            title_lines: lines,
            count: 1,
            keep_original_audio: keepOriginalAudio.value ? 1 : 0,
            read_titles: readTitles.value ? 1 : 0
        })
        notify("已提交")
        uni.redirectTo({ url: "/packages/pages/creation/creation" })
    } catch (e: any) {
        const msg = typeof e === "string" ? e : e?.msg || e?.message || e?.errMsg || "提交失败，请重试"
        notify(String(msg))
    } finally {
        submitting.value = false
    }
}
</script>

<style scoped>
:deep(.title-line-placeholder::placeholder) {
    font-size: 22rpx;
    color: #9ca3af;
}
</style>

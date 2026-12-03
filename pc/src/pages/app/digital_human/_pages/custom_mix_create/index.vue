<template>
    <div class="flex h-full min-h-0 gap-4">
        <div class="w-[280px] shrink-0 overflow-auto rounded-lg bg-white p-3">
            <div class="mb-3 text-sm font-medium">选择模板</div>
            <div v-if="!templates.length" class="text-sm text-tx-secondary">站长还没有上架模板</div>
            <button
                v-for="item in templates"
                :key="item.id"
                class="mb-2 w-full rounded-lg border p-3 text-left"
                :class="current?.id === item.id ? 'border-primary' : 'border-br'"
                @click="current = item">
                <div class="mb-2 flex justify-center">
                    <custom-mix-preview
                        :preview="item.preview"
                        :name="item.name"
                        :titles="item.titles"
                        :sub-titles="item.sub_titles"
                        :horizontal="item.horizontal" />
                </div>
                <div class="truncate text-sm font-medium">{{ item.name }}</div>
                <div class="mt-1 text-xs text-tx-secondary">
                    {{ item.horizontal ? "横版" : "竖版" }} · {{ item.resolution }}
                </div>
            </button>
        </div>
        <div class="min-w-0 flex-1 overflow-auto rounded-lg bg-white p-4">
            <template v-if="current">
                <div class="mb-1 text-lg font-medium">自定义新闻体</div>
                <div class="mb-4 text-base font-medium text-tx-secondary">{{ current.name }}</div>
                <div class="mb-4 flex flex-wrap items-start gap-4">
                    <custom-mix-preview
                        class="shrink-0"
                        size="live"
                        :preview="current.preview"
                        :name="current.name"
                        :titles="current.titles"
                        :sub-titles="current.sub_titles"
                        :line-texts="titleLines"
                        :horizontal="current.horizontal" />
                    <div class="min-w-[240px] flex-1 rounded bg-page p-3 text-sm leading-6 text-tx-secondary">
                        <div>画幅和分辨率已锁定：{{ current.horizontal ? "横版" : "竖版" }} / {{ current.resolution }}</div>
                        <div>默认 {{ Math.max(1, (current.preview?.titleLines || current.titles || []).length) }} 行标题。可以少填，也可以再加，最多 20 行。</div>
                        <div>预览里的字是样式示例，成片只用你填写的标题。</div>
                        <div>背景音乐：{{ current.has_bgm ? "使用模板曲目" : "不使用" }}</div>
                        <div>上传 1 条视频，标题叠在画面上。</div>
                    </div>
                </div>
                <el-form label-position="top">
                    <el-form-item label="背景视频">
                        <div class="mb-3 w-full rounded-lg bg-page px-3 py-2">
                            <div class="flex items-center justify-between gap-3">
                                <div class="min-w-0">
                                    <div class="text-sm">口播阅读</div>
                                    <div class="mt-0.5 text-xs text-tx-secondary">
                                        {{ readTitles ? "读完标题即结束成片" : "按视频原时长播放，标题一直在" }}
                                    </div>
                                </div>
                                <el-switch v-model="readTitles" />
                            </div>
                            <div class="my-2 h-px bg-br" />
                            <div class="flex items-center justify-between gap-3">
                                <div class="min-w-0">
                                    <div class="text-sm">视频原音</div>
                                    <div class="mt-0.5 text-xs text-tx-secondary">
                                        {{
                                            keepOriginalAudio
                                                ? readTitles
                                                    ? "保留原声并压低，避免盖过口播"
                                                    : "只保留视频原声，不叠配乐"
                                                : "关闭后成片没有原视频声音"
                                        }}
                                    </div>
                                </div>
                                <el-switch v-model="keepOriginalAudio" />
                            </div>
                        </div>
                        <upload
                            type="video"
                            show-progress
                            :limit="1"
                            :show-file-list="false"
                            :disabled="uploading"
                            accept=".mp4,.mov,video/mp4,video/quicktime"
                            @on-progress="onUploadProgress"
                            @success="onUploadSuccess"
                            @error="onUploadError">
                            <el-button :loading="uploading">{{
                                uploading ? `上传中 ${uploadPercent}%` : materialName ? "重新上传" : "上传视频"
                            }}</el-button>
                        </upload>
                        <div v-if="uploading" class="mt-2 w-full max-w-md">
                            <el-progress :percentage="uploadPercent" :stroke-width="8" />
                        </div>
                        <div v-if="materialName && !uploading" class="mt-2 flex items-center gap-2 text-sm">
                            <span class="text-emerald-600">上传成功</span>
                            <span class="min-w-0 flex-1 truncate text-tx-secondary">{{ materialName }}</span>
                            <el-button link type="danger" @click="clearMaterial">删除</el-button>
                        </div>
                    </el-form-item>
                    <el-form-item label="标题">
                        <div class="w-full">
                            <div v-for="(text, index) in titleLines" :key="index" class="mb-2 flex gap-2">
                                <el-input
                                    :model-value="titleLines[index]"
                                    :placeholder="linePlaceholder(index)"
                                    @update:model-value="(v) => (titleLines[index] = clipVisual(String(v || ''), index === 0 ? 12 : 15))" />
                                <el-button v-if="index > 0" link type="danger" @click="titleLines.splice(index, 1)">删除</el-button>
                            </div>
                            <el-button :disabled="titleLines.length >= 20" @click="titleLines.push('')">加一行</el-button>
                        </div>
                    </el-form-item>
                    <el-button type="primary" :loading="submitting" :disabled="uploading" @click="handleSubmit">开始生成</el-button>
                </el-form>
            </template>
            <div v-else class="text-sm text-tx-secondary">请先选择一套已上架模板</div>
        </div>
    </div>
</template>

<script setup lang="ts">
import { onMounted, ref, watch } from "vue"
import { createCustomMixVideo, getCustomMixTemplates } from "@/api/digital_human"
import { SidebarTypeEnum } from "../../_enums"
import CustomMixPreview from "../../_components/custom-mix-preview.vue"

const templates = ref<any[]>([])
const current = ref<any>(null)
const materials = ref<string[]>([])
const materialName = ref("")
const titleLines = ref<string[]>([""])
const count = ref(1)
const keepOriginalAudio = ref(false)
const readTitles = ref(false)
const submitting = ref(false)
const uploading = ref(false)
const uploadPercent = ref(0)

const clipVisual = (text: string, max: number) => {
    let w = 0
    let out = ""
    for (const ch of text) {
        if (out.length >= 60) break
        if (ch === " " || ch === "\t") {
            out += ch
            continue
        }
        const add = (ch.codePointAt(0) || 0) < 0x2e80 ? 0.5 : 1
        if (w + add > max + 1e-6) break
        out += ch
        w += add
    }
    return out
}

const visualWidth = (text: string) => {
    let w = 0
    for (const ch of text) {
        if (ch === " " || ch === "\t") continue
        w += (ch.codePointAt(0) || 0) < 0x2e80 ? 0.5 : 1
    }
    return w
}

watch(current, (item) => {
    count.value = 1
    readTitles.value = Number(item?.read_titles) === 1
    const laid = item?.preview?.titleLines
    const fromPreview = Array.isArray(laid) ? laid.map((line: any) => String(line?.text || "")).filter(Boolean) : []
    const titles = Array.isArray(item?.titles) ? item.titles : []
    const subs = titles.length > 1 || fromPreview.length ? [] : Array.isArray(item?.sub_titles) ? item.sub_titles : []
    const n = Math.max(1, Math.min(20, (fromPreview.length ? fromPreview : [...titles, ...subs].filter(Boolean)).length || 1))
    titleLines.value = Array.from({ length: n }, () => "")
})

const linePlaceholder = (index: number) =>
    index === 0 ? "主标题，12 字内，英文可加空格分词" : "副标题，15 字内，英文可加空格分词"

const onUploadProgress = (percent: number) => {
    uploading.value = true
    uploadPercent.value = Math.max(0, Math.min(100, Math.round(Number(percent) || 0)))
}

const onUploadSuccess = (response: any) => {
    const data = response?.data || response || {}
    const url = data.uri || data.url || ""
    uploading.value = false
    uploadPercent.value = 100
    if (!url) {
        feedback.msgError(response?.msg || "上传失败")
        return
    }
    materials.value = [url]
    materialName.value = data.name || data.filename || "已上传视频"
    feedback.msgSuccess("视频上传成功")
}

const onUploadError = () => {
    uploading.value = false
    uploadPercent.value = 0
}

const clearMaterial = () => {
    materials.value = []
    materialName.value = ""
    uploadPercent.value = 0
}

const handleSubmit = async () => {
    const lines = titleLines.value.map((item) => item.trim())
    while (lines.length && lines[lines.length - 1] === "") lines.pop()
    if (!current.value) return
    if (materials.value.length !== 1) {
        feedback.msgError("请上传 1 条视频")
        return
    }
    if (!lines.some(Boolean)) {
        feedback.msgError("请填写标题")
        return
    }
    if (lines.length > 20) {
        feedback.msgError("标题最多 20 行")
        return
    }
    if (lines[0] && visualWidth(lines[0]) > 12.01) {
        feedback.msgError("主标题最多 12 个字，英文按半角计")
        return
    }
    if (lines.slice(1).some((item) => visualWidth(item) > 15.01)) {
        feedback.msgError("副标题每一行最多 15 个字，英文按半角计")
        return
    }
    submitting.value = true
    try {
        await createCustomMixVideo({
            template_id: current.value.id,
            materials: materials.value,
            title_lines: lines,
            count: 1,
            keep_original_audio: keepOriginalAudio.value ? 1 : 0,
            read_titles: readTitles.value ? 1 : 0
        })
        feedback.msgSuccess("已提交，可在我的作品里查看")
        navigateTo(`/app/digital_human?type=${SidebarTypeEnum.MY_WORKS}`)
    } finally {
        submitting.value = false
    }
}

onMounted(async () => {
    const res: any = await getCustomMixTemplates()
    templates.value = Array.isArray(res) ? res : res?.lists || []
    current.value = templates.value[0] || null
})
</script>

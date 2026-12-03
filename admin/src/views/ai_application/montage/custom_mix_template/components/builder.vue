<template>
    <el-drawer
        :model-value="modelValue"
        :title="editingId ? '编辑模板' : '新建模板'"
        class="cm-drawer"
        :class="isLandscape ? 'cm-drawer--land' : 'cm-drawer--port'"
        :size="isLandscape ? '90%' : '960px'"
        destroy-on-close
        @close="emit('update:modelValue', false)">
        <div class="cm-builder" :class="isLandscape ? 'cm-builder--land' : 'cm-builder--port'">
            <div class="cm-builder__preview">
                <div
                    ref="previewEl"
                    class="cm-builder__stage relative mx-auto overflow-hidden bg-[#1a202c] bg-cover bg-center text-white"
                    :style="previewFrameStyle"
                    @mousemove="onDrag"
                    @mouseup="dragTarget = ''"
                    @mouseleave="dragTarget = ''">
                    <span class="cm-builder__ratio">{{ isLandscape ? "16:9" : "9:16" }}</span>
                    <div
                        v-for="(line, index) in laidLines"
                        :key="index"
                        class="absolute cursor-move max-w-[88%] overflow-hidden text-ellipsis whitespace-nowrap text-center font-bold leading-tight"
                        :style="lineStyle(line)"
                        @mousedown.stop="dragTarget = 'line-' + index">
                        {{ line.text }}
                    </div>
                </div>
                <p class="cm-builder__hint">画布比例与成片一致，可直接拖每一行。用户少填时，已填的行停在各自的位置；多出来的行排在最后一行下面。</p>
            </div>
            <div class="cm-builder__form min-w-0 flex-1 overflow-auto bg-white">
                <el-tabs v-model="tab">
                    <el-tab-pane label="起手预设" name="preset">
                        <div class="flex flex-wrap gap-2">
                            <el-button v-for="item in BUILDER_PRESETS" :key="item.name" @click="item.apply(state)">
                                {{ item.name }}
                            </el-button>
                        </div>
                    </el-tab-pane>
                    <el-tab-pane label="基础" name="basic">
                        <el-form label-width="88px">
                            <el-form-item label="名称">
                                <el-input v-model="state.name" maxlength="20" show-word-limit />
                            </el-form-item>
                            <el-form-item label="画幅">
                                <el-radio-group :model-value="isLandscape ? 1 : 0" @change="onOrient">
                                    <el-radio :label="0" :value="0">竖版 9:16</el-radio>
                                    <el-radio :label="1" :value="1">横版 16:9</el-radio>
                                </el-radio-group>
                            </el-form-item>
                            <el-form-item label="分辨率">
                                <el-select v-model="state.resolution" class="!w-[160px]">
                                    <el-option
                                        v-for="item in enums.resolutions || []"
                                        :key="item"
                                        :label="item"
                                        :value="item" />
                                </el-select>
                            </el-form-item>
                            <el-form-item label="背景">
                                <el-radio-group v-model="state.bg">
                                    <el-radio value="blur">模糊填充</el-radio>
                                    <el-radio value="color">黑底</el-radio>
                                    <el-radio value="image">背景图</el-radio>
                                </el-radio-group>
                                <span class="ml-2 text-xs leading-5 text-tx-secondary">只用于模板预览，成片画面用用户上传的视频。</span>
                            </el-form-item>
                            <el-form-item v-if="state.bg === 'image'" label="背景图">
                                <upload type="image" :limit="1" :show-file-list="false" @success="onBgImage">
                                    <el-button>上传背景图</el-button>
                                </upload>
                                <span class="ml-2 break-all text-xs">{{ state.bgImage }}</span>
                            </el-form-item>
                        </el-form>
                    </el-tab-pane>
                    <el-tab-pane label="标题" name="title">
                        <el-form label-width="88px">
                            <el-form-item label="标题">
                                <el-input
                                    :model-value="state.titleTexts[0]"
                                    class="!w-[240px]"
                                    placeholder="中文 12 字，英文约 24 字母"
                                    @update:model-value="(v) => (state.titleTexts[0] = clipVisual(String(v || ''), 12))" />
                            </el-form-item>
                            <el-form-item label="字号">
                                <el-input-number v-model="state.titleStyle.fontSize" :min="36" :max="120" />
                                <span class="ml-2 text-xs text-tx-secondary">竖版默认 72 / 副标题 50；横版默认 60 / 副标题 40。副标题约为标题七成。</span>
                            </el-form-item>
                            <el-form-item label="标题颜色">
                                <el-color-picker v-model="state.titleStyle.color" />
                            </el-form-item>
                            <el-form-item label="描边">
                                <el-input-number v-model="state.titleStyle.outline" :min="0" :max="20" />
                                <el-color-picker v-model="state.titleStyle.outlineColor" class="ml-2" />
                            </el-form-item>
                            <el-form-item label="底色">
                                <el-select v-model="state.titleStyle.box" class="!w-[160px]">
                                    <el-option
                                        v-for="item in enums.boxPresets || []"
                                        :key="item.value"
                                        :label="item.label"
                                        :value="item.value" />
                                </el-select>
                            </el-form-item>
                            <el-form-item label="副标题">
                                <el-button :disabled="state.subHeads.length >= MAX_SUBTITLES" @click="addSub">加一条</el-button>
                                <el-button :disabled="state.subHeads.length < 2" @click="centerSubtitles">副标题居中</el-button>
                                <el-button :disabled="state.subHeads.length < 1" @click="centerAllTitles">全部居中</el-button>
                                <span class="ml-2 text-xs text-tx-secondary">最多 19 个副标题，与出片合计 20 行一致。副标题居中：其余行对齐第一条副标题；全部居中：所有副标题对齐标题。仍可再单独拖。</span>
                            </el-form-item>
                            <el-form-item label="副标题颜色">
                                <el-color-picker v-model="state.subtitle.color" />
                                <span class="ml-2 text-xs leading-5 text-tx-secondary">
                                    下面填写的副标题内容只用于模板预览，不会带到用户出片里。用户使用时要自己输入副标题。
                                </span>
                            </el-form-item>
                            <el-form-item v-for="(head, index) in state.subHeads" :key="index" :label="'副标题' + (index + 1)">
                                <el-input
                                    :model-value="state.subTitleTexts[index]"
                                    class="!w-[220px]"
                                    placeholder="预览文案，中文 15 字，英文约 30 字母"
                                    @update:model-value="(v) => (state.subTitleTexts[index] = clipVisual(String(v || ''), 15))" />
                                <el-input-number v-model="head.fontSize" class="ml-2" :min="32" :max="90" />
                                <el-button class="ml-2" link type="danger" @click="removeSub(index)">删除</el-button>
                            </el-form-item>
                        </el-form>
                    </el-tab-pane>
                    <el-tab-pane label="音乐" name="audio">
                        <el-form label-width="88px">
                            <el-form-item label="背景音乐">
                                <el-switch v-model="state.bgmOn" />
                            </el-form-item>
                            <el-form-item v-if="state.bgmOn" label="音量">
                                <el-slider v-model="state.bgmVolume" :max="100" class="!w-[240px]" />
                            </el-form-item>
                            <el-form-item v-if="state.bgmOn" label="曲目">
                                <upload type="file" :limit="5" :show-file-list="false" @success="onBgm">
                                    <el-button>上传音乐</el-button>
                                </upload>
                                <div class="mt-2 w-full">
                                    <div v-for="(url, index) in state.bgmList" :key="url" class="mb-1 flex items-center gap-2">
                                        <span class="min-w-0 flex-1 truncate text-xs">{{ url }}</span>
                                        <el-button link type="danger" @click="state.bgmList.splice(index, 1)">删除</el-button>
                                    </div>
                                </div>
                            </el-form-item>
                            <el-form-item label="口播阅读">
                                <el-switch v-model="state.readTitles" />
                                <span class="ml-2 text-xs text-tx-secondary">打开后，用户出片时默认把填写的标题和副标题按顺序念出来。视频仍是一镜到底。</span>
                            </el-form-item>
                            <el-form-item v-if="state.readTitles" label="音色">
                                <el-select v-model="state.voice" class="!w-[220px]" clearable placeholder="默认音色">
                                    <el-option
                                        v-for="item in enums.voices || []"
                                        :key="item.voice"
                                        :label="item.name"
                                        :value="item.voice" />
                                </el-select>
                            </el-form-item>
                            <p class="text-xs text-tx-secondary">成片用用户上传的整段视频做背景，不再拆镜头。口播念用户填写的标题与副标题，不烧底部字幕，视频按原时长播完。</p>
                        </el-form>
                    </el-tab-pane>
                </el-tabs>
            </div>
        </div>
        <template #footer>
            <el-button @click="emit('update:modelValue', false)">取消</el-button>
            <el-button type="primary" :loading="saving" @click="handleSave">保存</el-button>
        </template>
    </el-drawer>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from "vue"
import feedback from "@/utils/feedback"
import { getCustomMixTemplateDetail, getCustomMixTemplateEnums, saveCustomMixTemplate } from "@/api/ai_application/digital_human/custom_mix_template"
import { BUILDER_PRESETS, MAX_SUBTITLES, buildPayload, emptyBuilder, layoutNewsLines, normalizeBuilder, recommendedTitleSizes, templatePreviewTexts, type BuilderState } from "../presets"

const props = defineProps<{ modelValue: boolean; editingId?: number }>()
const emit = defineEmits<{ "update:modelValue": [boolean]; saved: [] }>()

const tab = ref("preset")
const saving = ref(false)
const enums = ref<any>({})
const state = reactive<BuilderState>(emptyBuilder())
const dragTarget = ref("")
const previewEl = ref<HTMLElement | null>(null)
const frameH = ref(405)
let frameObserver: ResizeObserver | null = null

const bindPreviewEl = () => {
    frameObserver?.disconnect()
    const el = previewEl.value
    if (!el || typeof ResizeObserver === "undefined") return
    const apply = () => {
        const h = el.getBoundingClientRect().height
        if (h > 0) frameH.value = h
    }
    apply()
    frameObserver = new ResizeObserver(apply)
    frameObserver.observe(el)
}

onBeforeUnmount(() => {
    frameObserver?.disconnect()
    frameObserver = null
})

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

const isLandscape = computed(() => state.horizontal === true || state.horizontal === 1 || state.horizontal === "1")

const onOrient = (value: string | number | boolean) => {
    state.horizontal = value === 1 || value === true || value === "1"
}

const previewFrameStyle = computed(() => {
    const frame: Record<string, string> = { cursor: "move" }
    if (state.bg === "color") return { ...frame, backgroundColor: "#000000", backgroundImage: "none" }
    if (state.bg === "image" && state.bgImage) {
        return { ...frame, backgroundImage: `url("${state.bgImage}")` }
    }
    if (state.bg === "image") return { ...frame, backgroundColor: "#4a5568", backgroundImage: "none" }
    return { ...frame, backgroundImage: "linear-gradient(160deg,#4a5568,#1a202c)" }
})

const laidLines = computed(() =>
    layoutNewsLines({
        texts: templatePreviewTexts(state),
        sizes: [state.titleStyle.fontSize, ...state.subHeads.map((item) => item.fontSize)],
        xs: [state.titleX, ...state.subHeads.map((item) => item.x)],
        ys: [state.titleY, ...state.subHeads.map((item) => item.y)],
        titleY: state.titleY,
        fontSize: state.titleStyle.fontSize,
        horizontal: isLandscape.value,
        mode: state.titleStyle.box === "alt" ? "alt" : "solid",
        color: state.titleStyle.color,
        subtitleColor: state.subtitle.color,
        boxKey: state.titleStyle.box,
        outline: state.titleStyle.outline,
        outlineColor: state.titleStyle.outlineColor,
        wordArt: state.titleStyle.wordArt
    })
)

const lineStyle = (line: { x?: number; y: number; size: number; color: string; box: { bg: string; fg: string } | null; outline: number; outlineColor: string; wordArt: string }) => {
    const art: Record<string, string> = {
        white_grad: "#FFFFFF",
        red_grad: "#E02020",
        blue_grad: "#2A62F6",
        yellow_grad: "#FFB000",
        random_grad: "#5B4BFF"
    }
    const fill = line.box?.bg || art[line.wordArt] || ""
    return {
        top: `${line.y * 100}%`,
        left: `${(line.x ?? 0.5) * 100}%`,
        transform: "translateX(-50%)",
        fontSize: `${Math.max(12, line.size * (frameH.value / (isLandscape.value ? 1080 : 1920)))}px`,
        boxSizing: "border-box",
        color: line.box?.fg || line.color,
        background: fill || "transparent",
        padding: fill ? "6px 12px" : "4px 8px",
        borderRadius: fill ? "4px" : "0",
        WebkitTextStroke: !fill && line.outline > 0 ? `1px ${line.outlineColor}` : "0"
    }
}

const reset = (next?: Partial<BuilderState>) => {
    Object.assign(state, normalizeBuilder(next))
}

watch(
    () => props.modelValue,
    async (open) => {
        if (!open) return
        tab.value = "preset"
        if (!enums.value.resolutions || !Array.isArray(enums.value.voices)) {
            enums.value = (await getCustomMixTemplateEnums()) || {}
        }
        if (props.editingId) {
            const detail = await getCustomMixTemplateDetail({ id: props.editingId })
            const builder = { ...(detail?.builder || {}) }
            if ((!Array.isArray(builder.bgmList) || builder.bgmList.length === 0) && Array.isArray(detail?.bgm) && detail.bgm.length) {
                builder.bgmList = detail.bgm
                builder.bgmOn = true
            }
            reset(builder)
            state.name = detail?.name || state.name
            if (detail?.horizontal !== undefined && detail?.horizontal !== null) {
                state.horizontal = detail.horizontal === 1 || detail.horizontal === true || detail.horizontal === "1"
            }
        } else {
            reset()
        }
        requestAnimationFrame(bindPreviewEl)
    }
)

watch(isLandscape, () => requestAnimationFrame(bindPreviewEl))

const addSub = () => {
    if (state.subHeads.length >= MAX_SUBTITLES) return
    const refH = state.horizontal ? 1080 : 1920
    const last = state.subHeads[state.subHeads.length - 1]
    const lastY = last ? last.y : state.titleY
    const lastSize = last ? last.fontSize : state.titleStyle.fontSize
    const y = Number(Math.min(0.86, lastY + (lastSize * 1.8) / refH).toFixed(3))
    const suggested = recommendedTitleSizes(state.horizontal).sub
    const fromTitle = Math.round(state.titleStyle.fontSize * 0.68)
    state.subHeads.push({ x: 0.5, y, fontSize: Math.max(suggested, fromTitle) })
    state.subTitleTexts.push("")
}

const clampLineX = (value: unknown) => Number(Math.min(0.94, Math.max(0.06, Number(value) || 0.5)).toFixed(3))

const centerSubtitles = () => {
    const first = state.subHeads[0]
    if (!first) return
    const x = clampLineX(first.x)
    first.x = x
    state.subHeads.forEach((head, index) => {
        if (index > 0) head.x = x
    })
}

const centerAllTitles = () => {
    const x = clampLineX(state.titleX)
    state.titleX = x
    state.subHeads.forEach((head) => {
        head.x = x
    })
}

const removeSub = (index: number) => {
    state.subHeads.splice(index, 1)
    state.subTitleTexts.splice(index, 1)
}

const onDrag = (event: MouseEvent) => {
    if (!dragTarget.value.startsWith("line-")) return
    const index = Number(dragTarget.value.replace("line-", ""))
    const current = laidLines.value[index]
    if (!current) return
    const bounds = (event.currentTarget as HTMLElement).getBoundingClientRect()
    const x = Number(Math.min(0.94, Math.max(0.06, (event.clientX - bounds.left) / bounds.width)).toFixed(3))
    const y = Number(Math.min(0.9, Math.max(0.02, (event.clientY - bounds.top) / bounds.height)).toFixed(3))
    if (index === 0) {
        state.titleX = x
        state.titleY = y
        return
    }
    if (state.subHeads[index - 1]) {
        state.subHeads[index - 1].x = x
        state.subHeads[index - 1].y = y
    }
}

const uriOf = (response: any) => response?.uri || response?.url || response?.data?.uri || ""

const onBgImage = (response: any) => {
    state.bgImage = uriOf(response)
}

const onBgm = (response: any) => {
    const uri = uriOf(response)
    if (uri && !state.bgmList.includes(uri)) state.bgmList.push(uri)
}

const handleSave = async () => {
    if (!state.name.trim()) {
        feedback.msgError("请填写模板名称")
        tab.value = "basic"
        return
    }
    if (state.bg === "image" && !state.bgImage) {
        feedback.msgError("请上传背景图，或改用其他背景")
        tab.value = "basic"
        return
    }
    const title = state.titleTexts[0]?.trim() || ""
    const subs = state.subTitleTexts.map((item) => item.trim()).filter(Boolean)
    if (!title) {
        feedback.msgError("请填写标题")
        tab.value = "title"
        return
    }
    if (visualWidth(title) > 12.01 || subs.length > MAX_SUBTITLES || subs.some((item) => visualWidth(item) > 15.01)) {
        feedback.msgError("主标题最多 12 字，副标题最多 19 条且每条 15 字（英文按半角计）")
        tab.value = "title"
        return
    }
    saving.value = true
    try {
        await saveCustomMixTemplate(buildPayload(state, enums.value, props.editingId))
        feedback.msgSuccess("已保存")
        emit("saved")
        emit("update:modelValue", false)
    } finally {
        saving.value = false
    }
}
</script>

<style scoped>
.cm-drawer :deep(.el-drawer__body) {
    display: flex;
    flex-direction: column;
    overflow: hidden;
    padding-top: 12px;
    padding-bottom: 8px;
}
.cm-builder {
    display: flex;
    flex-direction: row;
    align-items: stretch;
    flex: 1;
    min-width: 0;
    min-height: 0;
    gap: 20px;
    overflow: hidden;
}
.cm-builder__preview {
    flex-shrink: 0;
}
.cm-builder--port .cm-builder__preview {
    width: 260px;
}
.cm-builder--land .cm-builder__preview {
    width: clamp(420px, 36vw, 640px);
}
.cm-builder__form {
    flex: 1 1 0;
    min-width: 0;
    min-height: 0;
    overflow: auto;
}
.cm-builder__stage {
    border-radius: 12px;
    box-shadow: 0 10px 28px rgba(15, 23, 42, 0.22);
}
.cm-builder--port .cm-builder__stage {
    width: 260px;
    height: 462px;
}
.cm-builder--land .cm-builder__stage {
    width: 100%;
    aspect-ratio: 16 / 9;
    height: auto;
}
.cm-builder__ratio {
    position: absolute;
    right: 10px;
    bottom: 8px;
    z-index: 2;
    padding: 2px 8px;
    border-radius: 999px;
    background: rgba(0, 0, 0, 0.45);
    font-size: 11px;
    font-weight: 600;
    letter-spacing: 0.04em;
    pointer-events: none;
}
.cm-builder__hint {
    margin-top: 8px;
    font-size: 12px;
    line-height: 1.5;
    color: var(--el-text-color-secondary);
}
</style>

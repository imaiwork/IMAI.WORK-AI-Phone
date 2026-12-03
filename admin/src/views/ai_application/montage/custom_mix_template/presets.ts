export interface TitleStyle {
    fontSize: number
    color: string
    outline: number
    outlineColor: string
    bold: boolean
    shadow: number
    shadowColor: string
    font: string
    box: string
    boxPadding: number
    boxRadius: number
    wordArt: string
}

export interface SubtitleStyle {
    y: number
    fontSize: number
    color: string
    outline: number
    outlineColor: string
    bold: boolean
    shadow: number
    shadowColor: string
    box: string
    boxPadding: number
    wordArt: string
}

export interface SubHead {
    x: number
    y: number
    fontSize: number
}

export interface BuilderState {
    name: string
    horizontal: boolean
    resolution: string
    bg: "blur" | "color" | "image"
    bgImage: string
    titleX: number
    titleY: number
    titleTexts: string[]
    subHeads: SubHead[]
    subTitleTexts: string[]
    titleStyle: TitleStyle
    subtitle: SubtitleStyle
    bgmOn: boolean
    bgmVolume: number
    bgmList: string[]
    filterCat: string
    vfx: number
    readTitles: boolean
    voice: string
    defaultCount: number
}

const flagOf = (value: unknown, fallback: boolean) => {
    if (value === true || value === 1 || value === "1") return true
    if (value === false || value === 0 || value === "0" || value === "") return false
    return fallback
}

const numOf = (value: unknown, fallback: number) => {
    const n = typeof value === "number" ? value : typeof value === "string" && value.trim() !== "" ? Number(value) : Number.NaN
    return Number.isFinite(n) ? n : fallback
}

/** 接口会把布尔和数字收成字符串。开关只认 true/false，对不上就会被改回关闭，音量和曲目跟着被清掉。 */
export function normalizeBuilder(raw?: Partial<BuilderState> | null): BuilderState {
    const base = emptyBuilder()
    if (!raw || typeof raw !== "object") return base
    const titleStyle = { ...base.titleStyle, ...(raw.titleStyle || {}) }
    const subtitle = { ...base.subtitle, ...(raw.subtitle || {}) }
    return {
        ...base,
        ...raw,
        name: typeof raw.name === "string" ? raw.name : base.name,
        horizontal: flagOf(raw.horizontal, base.horizontal),
        resolution: typeof raw.resolution === "string" && raw.resolution ? raw.resolution : base.resolution,
        bg: raw.bg === "color" || raw.bg === "image" || raw.bg === "blur" ? raw.bg : base.bg,
        bgImage: typeof raw.bgImage === "string" ? raw.bgImage : base.bgImage,
        titleX: numOf(raw.titleX, base.titleX),
        titleY: numOf(raw.titleY, base.titleY),
        ...splitTitleFields(raw, base),
        titleStyle: {
            ...titleStyle,
            fontSize: numOf(titleStyle.fontSize, base.titleStyle.fontSize),
            outline: numOf(titleStyle.outline, base.titleStyle.outline),
            bold: flagOf(titleStyle.bold, base.titleStyle.bold),
            shadow: numOf(titleStyle.shadow, base.titleStyle.shadow),
            boxPadding: numOf(titleStyle.boxPadding, base.titleStyle.boxPadding),
            boxRadius: numOf(titleStyle.boxRadius, base.titleStyle.boxRadius)
        },
        subtitle: {
            ...subtitle,
            y: numOf(subtitle.y, base.subtitle.y),
            fontSize: numOf(subtitle.fontSize, base.subtitle.fontSize),
            outline: numOf(subtitle.outline, base.subtitle.outline),
            bold: flagOf(subtitle.bold, base.subtitle.bold),
            shadow: numOf(subtitle.shadow, base.subtitle.shadow),
            boxPadding: numOf(subtitle.boxPadding, base.subtitle.boxPadding)
        },
        bgmOn: flagOf(raw.bgmOn, base.bgmOn),
        bgmVolume: numOf(raw.bgmVolume, base.bgmVolume),
        bgmList: Array.isArray(raw.bgmList) ? raw.bgmList.map((item) => String(item ?? "")).filter(Boolean) : base.bgmList,
        filterCat: typeof raw.filterCat === "string" && raw.filterCat ? raw.filterCat : base.filterCat,
        vfx: numOf(raw.vfx, base.vfx),
        readTitles: flagOf(raw.readTitles, base.readTitles),
        voice: typeof raw.voice === "string" ? raw.voice : base.voice,
        defaultCount: numOf(raw.defaultCount, base.defaultCount)
    }
}

export const MAX_TITLE_LINES = 20
export const MAX_SUBTITLES = MAX_TITLE_LINES - 1

/** 竖版 72/50，横版 60/40。副标题约标题七成，成片里 24 会看不清。 */
export function recommendedTitleSizes(horizontal: boolean) {
    return horizontal ? { title: 60, sub: 40 } : { title: 72, sub: 50 }
}

export function emptyBuilder(): BuilderState {
    return {
        name: "",
        horizontal: false,
        resolution: "1080p",
        bg: "blur",
        bgImage: "",
        titleX: 0.5,
        titleY: 0.08,
        titleTexts: ["标题示例"],
        subHeads: [],
        subTitleTexts: [],
        titleStyle: {
            fontSize: 72,
            color: "#FFFFFF",
            outline: 4,
            outlineColor: "#000000",
            bold: true,
            shadow: 0,
            shadowColor: "#000000",
            font: "",
            box: "none",
            boxPadding: 14,
            boxRadius: 0,
            wordArt: ""
        },
        subtitle: {
            y: 0.82,
            fontSize: 50,
            color: "#FFFFFF",
            outline: 3,
            outlineColor: "#000000",
            bold: true,
            shadow: 0,
            shadowColor: "#000000",
            box: "none",
            boxPadding: 14,
            wordArt: ""
        },
        bgmOn: false,
        bgmVolume: 20,
        bgmList: [],
        filterCat: "无",
        vfx: 60,
        readTitles: false,
        voice: "",
        defaultCount: 1
    }
}

export const BUILDER_PRESETS: Array<{ name: string; apply: (state: BuilderState) => void }> = [
    {
        name: "大字报·黑白交替",
        apply(state) {
            const sizes = recommendedTitleSizes(state.horizontal)
            Object.assign(state.titleStyle, {
                fontSize: sizes.title,
                color: "#111111",
                box: "alt",
                boxPadding: 16,
                boxRadius: 8,
                wordArt: "",
                outline: 4,
                outlineColor: "#000000",
                bold: true,
                shadow: 0
            })
            Object.assign(state.subtitle, {
                fontSize: sizes.sub,
                color: "#FFFFFF",
                box: "black",
                boxPadding: 14,
                wordArt: "",
                outline: 4
            })
            state.subHeads.forEach((head) => {
                head.fontSize = sizes.sub
            })
            state.titleY = 0.08
            state.subtitle.y = 0.82
            state.filterCat = "无"
            state.vfx = 40
        }
    },
    {
        name: "促销·红底爆点",
        apply(state) {
            const sizes = recommendedTitleSizes(state.horizontal)
            Object.assign(state.titleStyle, {
                fontSize: state.horizontal ? 64 : 76,
                color: "#FFFFFF",
                box: "red",
                boxPadding: 16,
                boxRadius: 0,
                wordArt: "",
                outline: 4
            })
            Object.assign(state.subtitle, {
                fontSize: sizes.sub,
                color: "#FFE24B",
                box: "none",
                outline: 7,
                outlineColor: "#111111",
                shadow: 6
            })
            state.subHeads.forEach((head) => {
                head.fontSize = sizes.sub
            })
            state.titleY = 0.08
            state.subtitle.y = 0.8
            state.filterCat = "随机"
            state.vfx = 75
        }
    },
    {
        name: "抖音·黄字红边",
        apply(state) {
            const sizes = recommendedTitleSizes(state.horizontal)
            Object.assign(state.titleStyle, {
                fontSize: state.horizontal ? 64 : 76,
                color: "#FFE24B",
                box: "none",
                wordArt: "",
                outline: 10,
                outlineColor: "#E02020",
                shadow: 12,
                shadowColor: "#0033FF"
            })
            Object.assign(state.subtitle, {
                fontSize: sizes.sub,
                color: "#FFFFFF",
                box: "none",
                outline: 6,
                outlineColor: "#1D4ED8",
                shadow: 6
            })
            state.subHeads.forEach((head) => {
                head.fontSize = sizes.sub
            })
            state.titleY = 0.09
            state.subtitle.y = 0.82
            state.filterCat = "随机"
            state.vfx = 70
        }
    },
    {
        name: "科普·清爽蓝",
        apply(state) {
            const sizes = recommendedTitleSizes(state.horizontal)
            Object.assign(state.titleStyle, {
                fontSize: sizes.title,
                color: "#FFFFFF",
                box: "none",
                outline: 8,
                outlineColor: "#0891B2",
                shadow: 8
            })
            Object.assign(state.subtitle, { fontSize: sizes.sub, color: "#FFFFFF", box: "black", boxPadding: 12 })
            state.subHeads.forEach((head) => {
                head.fontSize = sizes.sub
            })
            state.titleY = 0.08
            state.subtitle.y = 0.83
            state.filterCat = "无"
            state.vfx = 35
        }
    },
    {
        name: "品牌·白底沉稳",
        apply(state) {
            const sizes = recommendedTitleSizes(state.horizontal)
            Object.assign(state.titleStyle, {
                fontSize: sizes.title,
                color: "#111111",
                box: "white",
                boxPadding: 16,
                boxRadius: 10,
                font: "Alibaba PuHuiTi 2.0 65 Medium"
            })
            Object.assign(state.subtitle, { fontSize: sizes.sub, color: "#FFFFFF", box: "black", boxPadding: 12 })
            state.subHeads.forEach((head) => {
                head.fontSize = sizes.sub
            })
            state.titleY = 0.08
            state.subtitle.y = 0.84
            state.filterCat = "无"
            state.vfx = 25
        }
    }
]

const ALT_BG = ["#000000", "#FFFFFF", "#000000"]
const ALT_FG = ["#FFFFFF", "#111111", "#FFFFFF"]

const BOXES: Record<string, { bg: string; fg: string }> = {
    white: { bg: "#FFFFFF", fg: "#111111" },
    black: { bg: "#000000", fg: "#FFFFFF" },
    red: { bg: "#E02020", fg: "#FFFFFF" },
    yellow: { bg: "#FFD400", fg: "#111111" }
}

export function templatePreviewTexts(state: BuilderState) {
    return [
        state.titleTexts[0]?.trim() || "标题示例",
        ...state.subTitleTexts.map((item, index) => item.trim() || `副标题${index + 1}`)
    ]
}

function splitTitleFields(raw: Partial<BuilderState>, base: BuilderState) {
    let titleTexts = Array.isArray(raw.titleTexts) ? raw.titleTexts.map((item) => String(item ?? "")) : [...base.titleTexts]
    let subTitleTexts = Array.isArray(raw.subTitleTexts) ? raw.subTitleTexts.map((item) => String(item ?? "")) : []
    let subHeads = Array.isArray(raw.subHeads)
        ? raw.subHeads.map((item) => ({ x: numOf(item?.x, 0.5), y: numOf(item?.y, 0.2), fontSize: numOf(item?.fontSize, 48) }))
        : []
    const filled = titleTexts.map((item) => item.trim()).filter(Boolean)
    if (filled.length > 1 && !subTitleTexts.some((item) => item.trim())) {
        subTitleTexts = filled.slice(1, MAX_TITLE_LINES)
        titleTexts = [filled[0]]
    }
    titleTexts = [titleTexts.find((item) => item.trim()) || "标题示例"]
    subTitleTexts = subTitleTexts.slice(0, MAX_SUBTITLES)
    subHeads = subTitleTexts.map((_, index) => ({
        x: numOf(subHeads[index]?.x, 0.5),
        y: numOf(subHeads[index]?.y, 0.2),
        fontSize: numOf(subHeads[index]?.fontSize, 48)
    }))
    const piled = subHeads.length > 0 && subHeads.every((item) => Math.abs(item.y - subHeads[0].y) < 0.015)
    if (piled) {
        const titleY = numOf(raw.titleY, base.titleY)
        const titleFont = numOf(raw.titleStyle?.fontSize, base.titleStyle.fontSize)
        let cursor = titleY
        let prevSize = titleFont
        subHeads = subHeads.map((item) => {
            cursor = Math.min(0.86, cursor + (prevSize * 1.8) / 1920)
            prevSize = item.fontSize
            return { ...item, y: Number(cursor.toFixed(3)) }
        })
    }
    return { titleTexts, subTitleTexts, subHeads }
}

export const LINE_WRAP_VISUAL_WIDTH = 11

export function visualWidthText(text: string): number {
    let w = 0
    for (const ch of text) {
        const code = ch.codePointAt(0) || 0
        w += code < 0x2e80 ? 0.5 : 1
    }
    return w
}

export function splitTextToWidth(text: string, maxWidth: number): string[] {
    const lines: string[] = []
    let cur = ""
    for (const ch of text) {
        const next = cur + ch
        if (cur && visualWidthText(next) > maxWidth) {
            lines.push(cur)
            cur = ch
        } else {
            cur = next
        }
    }
    if (cur) lines.push(cur)
    return lines.length ? lines : [text]
}

function lineBlockHeightNorm(text: string, size: number, refH: number): number {
    const rows = Math.max(1, splitTextToWidth(text, LINE_WRAP_VISUAL_WIDTH).length)
    const lineH = (size * 1.32) / refH
    const inner = (size * 0.14) / refH
    return rows * lineH + Math.max(0, rows - 1) * inner + (size * 0.45) / refH
}

/** 按实际行数重排。行数和模板默认不一样时，字号和间距跟着变。 */
export function layoutNewsLines(input: {
    texts: string[]
    sizes?: number[]
    xs?: number[]
    ys?: number[]
    titleY: number
    fontSize: number
    horizontal: boolean
    mode: "alt" | "solid"
    color: string
    subtitleColor?: string
    boxKey: string
    outline: number
    outlineColor: string
    wordArt: string
}) {
    const texts = input.texts.map((item) => item.trim()).filter(Boolean)
    const n = texts.length
    if (!n) return []
    const rawSizes = texts.map((_, index) => Math.max(24, input.sizes?.[index] || input.fontSize || 72))
    const start = Math.min(0.8, Math.max(0.02, input.titleY || 0.08))
    const band = 0.9 - start
    const refH = input.horizontal ? 1080 : 1920
    const measure = (scale: number) => {
        const heights = rawSizes.map((size) => (size * scale * 1.45) / refH)
        const gaps = rawSizes.map((size) => (size * scale * 0.35) / refH)
        const total = heights.reduce((sum, item) => sum + item, 0) + gaps.slice(0, -1).reduce((sum, item) => sum + item, 0)
        return { heights, gaps, total }
    }
    const savedYs = Array.isArray(input.ys) ? input.ys : []
    let scale = 1
    let metric = measure(scale)
    if (!savedYs.length && metric.total > band && metric.total > 0) {
        scale = Math.max(28 / Math.max(...rawSizes), band / metric.total)
        metric = measure(scale)
        if (metric.total > band && n > 1) {
            const gap = Math.max(0, (band - metric.heights.reduce((sum, item) => sum + item, 0)) / (n - 1))
            metric.gaps = rawSizes.map(() => gap)
        }
    }
    if (!savedYs.length) {
        let blockTotal = 0
        texts.forEach((text, index) => {
            const sz = Math.max(24, Math.round(rawSizes[index] * scale))
            blockTotal += lineBlockHeightNorm(text, sz, refH)
            if (index < n - 1) blockTotal += Math.max(metric.gaps[index] || 0, (sz * 0.22) / refH)
        })
        if (blockTotal > band && blockTotal > 0) {
            scale = Math.max(28 / Math.max(...rawSizes), scale * (band / blockTotal))
            metric = measure(scale)
        }
    }
    let cursor = start
    const out: any[] = []
    for (let index = 0; index < texts.length; index++) {
        const text = texts[index]
        const even = index % 2 === 0
        const preset = input.boxKey && input.boxKey !== "none" && input.boxKey !== "alt" ? BOXES[input.boxKey] : null
        const alt = input.mode === "alt"
        const lineColor = index === 0 ? input.color : input.subtitleColor || input.color
        const box = alt
            ? { bg: even ? "#FFFFFF" : "#000000", fg: even ? "#111111" : "#FFFFFF" }
            : preset
              ? { bg: preset.bg, fg: lineColor.toUpperCase() === "#FFFFFF" ? preset.fg : lineColor }
              : null
        const saved = Number(savedYs[index])
        const size = Math.max(24, Math.round(rawSizes[index] * scale))
        const y = Number.isFinite(saved) ? Math.min(0.9, Math.max(0.02, saved)) : Number(cursor.toFixed(4))
        const savedX = Number(input.xs?.[index])
        const x = Number.isFinite(savedX) ? Math.min(0.94, Math.max(0.06, savedX)) : 0.5
        const gap = index < n - 1 ? Math.max(metric.gaps[index] || 0, (size * 0.22) / refH) : 0
        out.push({
            text,
            x,
            y,
            size,
            color: box ? box.fg : lineColor,
            box,
            outline: box ? 0 : input.outline,
            outlineColor: input.outlineColor || "#000000",
            wordArt: box ? "" : input.wordArt || "",
            layoutFixed: savedYs.length > 0
        })
        cursor = y + lineBlockHeightNorm(text, size, refH) + gap
        if (cursor > 0.92) break
    }
    return out
}

export function buildPayload(state: BuilderState, enums: any, id?: number) {
    const boxes = enums?.boxPresets || []
    const pick = (key: string) => (key && key !== "none" ? boxes.find((item: any) => item.value === key) : null)
    const titleBox = state.titleStyle.box === "alt" ? null : pick(state.titleStyle.box)
    const subtitleBox = pick(state.subtitle.box)
    const alt = state.titleStyle.box === "alt"
    const stylePatch: Record<string, any> = {
        titleY: state.titleY,
        titleFontSize: state.titleStyle.fontSize,
        titleColor: state.titleStyle.color,
        titleOutline: state.titleStyle.outline,
        titleOutlineColour: state.titleStyle.outlineColor || "#000000",
        titleBold: state.titleStyle.bold !== false,
        subtitleY: state.subtitle.y,
        subtitleFontSize: state.subtitle.fontSize,
        subtitleColor: state.subtitle.color,
        subtitleOutline: state.subtitle.outline,
        subtitleOutlineColour: state.subtitle.outlineColor || "#000000",
        subtitleBold: state.subtitle.bold !== false,
        bgmVolume: state.bgmOn ? state.bgmVolume / 100 : 0,
        allowVfxEffect: false,
        allowFilter: false,
        allowTransition: false,
        readTitles: state.readTitles,
        titleLineMode: alt ? "alt" : "solid",
        titleBoxKey: state.titleStyle.box || "none",
        backgroundFill: state.bg === "color" ? { type: "Color", color: "#000000" } : { type: "Blur", radius: 0.1 }
    }
    if (!state.bgmOn) stylePatch.bgmStyle = ""
    if (state.titleStyle.shadow) {
        stylePatch.titleShadow = state.titleStyle.shadow
        stylePatch.titleShadowColor = state.titleStyle.shadowColor || "#000000"
    }
    if (state.subtitle.shadow) {
        stylePatch.subtitleShadow = state.subtitle.shadow
        stylePatch.subtitleShadowColor = state.subtitle.shadowColor || "#000000"
    }
    if (state.titleStyle.font) stylePatch.titleFont = state.titleStyle.font
    const lineXs = [state.titleX, ...state.subHeads.map((item) => item.x)]
    const lineYs = [state.titleY, ...state.subHeads.map((item) => item.y)]
    stylePatch.lineXs = lineXs
    stylePatch.lineYs = lineYs
    if (state.subHeads.length) {
        stylePatch.subHeadingFontSizes = state.subHeads.map((item) => item.fontSize)
        stylePatch.subHeadingYs = state.subHeads.map((item) => item.y)
    }
    if (alt) {
        stylePatch.titleBoxColor = "#FFFFFF"
        stylePatch.titleColor = "#111111"
        stylePatch.titleBoxPadding = state.titleStyle.boxPadding
        stylePatch.titleBoxRadius = state.titleStyle.boxRadius
        stylePatch.subHeadingBoxColors = ALT_BG
        stylePatch.subHeadingColors = ALT_FG
    } else if (titleBox?.bg) {
        stylePatch.titleBoxColor = titleBox.bg
        stylePatch.titleColor = state.titleStyle.color === "#FFFFFF" ? titleBox.fg : state.titleStyle.color
        stylePatch.titleBoxPadding = state.titleStyle.boxPadding
        stylePatch.titleBoxRadius = state.titleStyle.boxRadius
    }
    if (state.titleStyle.wordArt) stylePatch.titleEffectColorStyle = state.titleStyle.wordArt
    if (subtitleBox) {
        stylePatch.subtitleBoxColor = subtitleBox.bg
        stylePatch.subtitleColor = state.subtitle.color === "#FFFFFF" ? subtitleBox.fg : state.subtitle.color
        stylePatch.subtitleBoxPadding = state.subtitle.boxPadding
    }
    const titleLines = layoutNewsLines({
        texts: templatePreviewTexts(state),
        sizes: [state.titleStyle.fontSize, ...state.subHeads.map((item) => item.fontSize)],
        xs: lineXs,
        ys: lineYs,
        titleY: state.titleY,
        fontSize: state.titleStyle.fontSize,
        horizontal: state.horizontal,
        mode: alt ? "alt" : "solid",
        color: state.titleStyle.color,
        subtitleColor: state.subtitle.color,
        boxKey: state.titleStyle.box,
        outline: state.titleStyle.outline,
        outlineColor: state.titleStyle.outlineColor || "#000000",
        wordArt: state.titleStyle.wordArt || ""
    })
    const preview = {
        horizontal: state.horizontal,
        bg:
            state.bg === "color"
                ? "#000000"
                : state.bg === "image" && state.bgImage
                  ? `url("${state.bgImage}")`
                  : "linear-gradient(160deg,#4a5568,#1a202c)",
        titleText: titleLines[0]?.text || "标题示例",
        titleColor: stylePatch.titleColor,
        subtitleColor: stylePatch.subtitleColor,
        titleY: state.titleY,
        titleSize: state.titleStyle.fontSize,
        titleOutline: state.titleStyle.outline,
        titleOutlineColor: state.titleStyle.outlineColor || "#000000",
        titleWordArt: state.titleStyle.wordArt || "",
        titleBox: titleLines[0]?.box || null,
        titleLineMode: alt ? "alt" : "solid",
        titleLines,
        subTitles: []
    }
    return {
        ...(id ? { id } : {}),
        name: state.name.trim(),
        horizontal: state.horizontal ? 1 : 0,
        resolution: state.resolution,
        titles: [state.titleTexts[0]?.trim() || ""].filter(Boolean).slice(0, 1),
        sub_titles: state.subTitleTexts.map((item) => item.trim()).filter(Boolean).slice(0, MAX_SUBTITLES),
        bgm: state.bgmOn ? state.bgmList : [],
        background_images: state.bg === "image" && state.bgImage ? [state.bgImage] : [],
        voice: state.voice,
        default_count: 1,
        style_patch: stylePatch,
        builder: { ...JSON.parse(JSON.stringify(state)), name: state.name.trim() },
        preview
    }
}

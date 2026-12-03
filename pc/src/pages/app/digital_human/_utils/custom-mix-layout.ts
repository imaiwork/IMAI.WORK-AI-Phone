export const LINE_WRAP_VISUAL_WIDTH = 99

export function visualWidthText(text: string): number {
    let w = 0
    for (const ch of text) {
        const code = ch.codePointAt(0) || 0
        w += code < 0x2e80 ? 0.5 : 1
    }
    return w
}

function isCountSpace(ch: string): boolean {
    return ch === " " || ch === "\t" || ch === "\n" || ch === "\r"
}

/** 字数：中文/表情 1，英文/数字 0.5，空格不计，方便按单词分开写 */
export function titleCountWidth(text: string): number {
    let w = 0
    for (const ch of text) {
        if (isCountSpace(ch)) continue
        const code = ch.codePointAt(0) || 0
        w += code < 0x2e80 ? 0.5 : 1
    }
    return w
}

/** 中文/表情 1 字，英文/数字 0.5 字，空格保留但不占额度 */
export function clipToVisualWidth(text: string, max: number): string {
    let w = 0
    let out = ""
    for (const ch of text) {
        if (out.length >= 60) break
        if (isCountSpace(ch)) {
            out += ch
            continue
        }
        const code = ch.codePointAt(0) || 0
        const add = code < 0x2e80 ? 0.5 : 1
        if (w + add > max + 1e-6) break
        out += ch
        w += add
    }
    return out
}

export function formatVisualCount(text: string): string {
    const w = titleCountWidth(text)
    return Number.isInteger(w) ? String(w) : w.toFixed(1)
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

export function lineBlockHeightNorm(text: string, size: number, refH: number): number {
    const rows = Math.max(1, splitTextToWidth(text, LINE_WRAP_VISUAL_WIDTH).length)
    const lineH = (size * 1.32) / refH
    const inner = (size * 0.14) / refH
    return rows * lineH + Math.max(0, rows - 1) * inner + (size * 0.45) / refH
}

export function asNormYs(value: unknown): number[] {
    const list = Array.isArray(value)
        ? value
        : value && typeof value === "object"
          ? Object.values(value as Record<string, unknown>)
          : []
    return list.map((y) => Number(y)).filter((y) => Number.isFinite(y)).map((y) => Math.min(0.96, Math.max(0.02, y)))
}

/** 副标题之间的顶距：有模板就用模板，多出来的行继续按这个间距排，不压到同一行。 */
export function subtitleStep(lineYs: number[], sizes: number[], mainSize: number, refH: number): number {
    const norm = asNormYs(lineYs)
    const height = Math.max(1, refH)
    const refSize = Math.max(24, Number(sizes[Math.max(0, sizes.length - 1)] || sizes[1] || mainSize) || 48)
    const minStep = Math.max(0.09, (refSize * 1.9) / height)
    if (norm.length >= 3) {
        const subGaps: number[] = []
        for (let g = 1; g < norm.length - 1; g++) subGaps.push(norm[g + 1] - norm[g])
        if (subGaps.length) return Math.max(0.04, subGaps.reduce((sum, item) => sum + item, 0) / subGaps.length)
    }
    if (norm.length >= 2) return Math.max(0.04, norm[norm.length - 1] - norm[norm.length - 2])
    return minStep
}

export function resolveLineYPositions(
    lineCount: number,
    lineYs: number[],
    sizes: number[],
    mainSize: number,
    refH: number
): number[] {
    if (lineCount <= 0) return []
    const norm = asNormYs(lineYs)
    if (!norm.length) {
        if (lineCount === 1) return [0.08]
        const step = subtitleStep([], sizes, mainSize, refH)
        return Array.from({ length: lineCount }, (_, i) => Number((0.08 + i * step).toFixed(4)))
    }
    const slotN = norm.length
    const step = subtitleStep(norm, sizes, mainSize, refH)
    const out: number[] = []
    for (let i = 0; i < lineCount; i++) {
        if (i < slotN) {
            out.push(Number(norm[i].toFixed(4)))
            continue
        }
        out.push(Number((out[i - 1] + step).toFixed(4)))
    }
    return out
}

/** 第 N 行对第 N 个槽位；多出来的行沿用最后一个槽位 */
export function mapFixedLayoutSlots(lineCount: number, slotCount: number): number[] {
    if (lineCount <= 0 || slotCount <= 0) return []
    return Array.from({ length: lineCount }, (_, i) => Math.min(i, slotCount - 1))
}

/** 保留中间空行，只去掉末尾空白，避免副标题顶到主标题位置 */
export function keepTitleSlots(texts: string[]): string[] {
    const list = texts.map((item) => String(item || "").trim())
    while (list.length && list[list.length - 1] === "") list.pop()
    return list
}

export function isMostlyLatin(text: string): boolean {
    const chars = [...String(text || "")]
    if (!chars.length) return false
    return visualWidthText(text) <= chars.length * 0.65
}

/** 中文黑体下英文字面偏小，副标题再按模板字号会看不清 */
export function latinOpticalSize(size: number, text: string, titleSize: number): number {
    const base = Math.max(16, Number(size) || 16)
    const title = Math.max(base, Number(titleSize) || base)
    if (!isMostlyLatin(text) || base >= title) return base
    const boosted = Math.round(base * 1.55)
    const floor = Math.round(title * 0.72)
    return Math.max(base, Math.min(title, Math.max(boosted, floor)))
}

/** 有字的行从第一行有内容的槽位起连续排布，中间空行不留空洞 */
export function compactFilledSlots(texts: string[]): Record<number, number> {
    const filled: number[] = []
    texts.forEach((text, index) => {
        if (String(text || "").trim()) filled.push(index)
    })
    if (!filled.length) return {}
    const start = filled[0]
    const map: Record<number, number> = {}
    filled.forEach((index, order) => {
        map[index] = start + order
    })
    return map
}
<template>
    <div class="cm-preview" @click.stop>
        <div class="cm-frame" :class="{ 'cm-frame--live': size === 'live' }" :style="frameStyle(false)">
            <div v-for="layer in layers" :key="layer.key" class="cm-line" :style="lineStyle(layer, false)">
                {{ layer.text }}
            </div>
            <div v-if="size === 'thumb'" class="cm-badge" @click.stop="openLarge">预览</div>
        </div>
        <el-dialog v-model="visible" title="模板预览" width="720px" append-to-body destroy-on-close>
            <div class="flex justify-center">
                <div class="cm-frame" :style="frameStyle(true)">
                    <div v-for="layer in layers" :key="layer.key" class="cm-line" :style="lineStyle(layer, true)">
                        {{ layer.text }}
                    </div>
                </div>
            </div>
        </el-dialog>
    </div>
</template>

<script setup lang="ts">
import { computed, ref } from "vue";
import {
    asNormYs,
    compactFilledSlots,
    keepTitleSlots,
    latinOpticalSize,
    lineBlockHeightNorm,
    resolveLineYPositions,
    subtitleStep,
    visualWidthText,
} from "../_utils/custom-mix-layout";

const props = withDefaults(
    defineProps<{
        preview?: any;
        name?: string;
        titles?: string[];
        subTitles?: string[];
        lineTexts?: string[];
        horizontal?: boolean | number;
        size?: "thumb" | "live";
    }>(),
    { size: "thumb" }
);

const visible = ref(false);

const parsed = computed(() => {
    const raw = props.preview;
    if (!raw) return {};
    if (typeof raw === "string") {
        try {
            const data = JSON.parse(raw);
            return data && typeof data === "object" ? data : {};
        } catch {
            return {};
        }
    }
    return raw;
});

const isHorizontal = computed(() => {
    const value = parsed.value.horizontal ?? props.horizontal;
    return value === true || value === 1 || value === "1";
});

const stackLines = (texts: string[], preview: any, horizontal: boolean) => {
    const list = keepTitleSlots(texts);
    const n = list.length;
    if (!n || !list.some(Boolean)) return [];
    const mainSize = Math.max(28, Number(preview.titleSize) || 72);
    const start = Math.min(0.8, Math.max(0.02, Number(preview.titleY ?? 0.08)));
    const refH = horizontal ? 1080 : 1920;
    const refW = horizontal ? 1920 : 1080;
    const templateLines = Array.isArray(preview.titleLines) ? preview.titleLines : [];
    const subTitleYs = Array.isArray(preview.subTitles)
        ? preview.subTitles.map((item: any) => Number(item?.y)).filter((y: number) => Number.isFinite(y))
        : [];
    const titleY = Number(preview.titleY);
    const fromLineYs = asNormYs(preview.lineYs);
    const fromLaid = asNormYs(templateLines.map((item: any) => item?.y));
    const styleYs =
        fromLineYs.length >= 2
            ? fromLineYs
            : fromLaid.length >= 2
              ? fromLaid
              : Number.isFinite(titleY) && subTitleYs.length
                ? asNormYs([titleY, ...subTitleYs])
                : fromLineYs;
    const styleXs = asNormYs(preview.lineXs).length
        ? asNormYs(preview.lineXs)
        : templateLines.map((item: any) => Number(item?.x));
    const subSizes = Array.isArray(preview.subHeadingFontSizes)
        ? preview.subHeadingFontSizes.map((s: any) => Math.max(24, Number(s) || 48))
        : templateLines.slice(1).map((item: any) => Math.max(24, Number(item?.size) || 48));
    const fallbackSub = Math.max(24, Number(subSizes[0]) || 48);
    const filledMap = compactFilledSlots(list);
    const fixedLayout = styleYs.length > 0;
    const maxIndex = fixedLayout ? list.length : Math.max(list.length, ...Object.values(filledMap), 0);
    const sizeList = Array.from({ length: Math.max(1, maxIndex) }, (_, index) =>
        index === 0 ? mainSize : Math.max(24, Number(subSizes[index - 1]) || fallbackSub)
    );
    const resolvedYs = fixedLayout ? resolveLineYPositions(list.length, styleYs, sizeList, mainSize, refH) : [];
    const slotCount = styleYs.length;
    const alt = preview.titleLineMode === "alt";
    let cursor = start;
    const out: any[] = [];
    for (let index = 0; index < list.length; index++) {
        const text = list[index];
        if (!text) continue;
        const display = fixedLayout ? index : filledMap[index] ?? index;
        const even = display % 2 === 0;
        const slot = slotCount > 0 ? Math.min(display, slotCount - 1) : display;
        const sample = templateLines[slot] || templateLines[index];
        const titleColor = preview.titleColor || "#FFFFFF";
        const subColor = preview.subtitleColor || titleColor;
        const lineColor = slot === 0 ? titleColor : subColor;
        let box = sample?.box
            ? sample.box
            : alt
              ? { bg: even ? "#FFFFFF" : "#000000", fg: even ? "#111111" : "#FFFFFF" }
              : preview.titleBox?.bg
                ? slot === 0
                    ? preview.titleBox
                    : { bg: preview.titleBox.bg, fg: lineColor }
                : null;
        const size = latinOpticalSize(sizeList[slot] || (slot === 0 ? mainSize : fallbackSub), text, mainSize);
        const explicitY = resolvedYs.length ? resolvedYs[display] : Number(sample?.y ?? styleYs[slot]);
        const y = Number.isFinite(explicitY) ? Math.max(0.02, explicitY) : cursor;
        const savedX = Number(styleXs[slot] ?? sample?.x);
        const x = Number.isFinite(savedX) ? Math.min(0.94, Math.max(0.06, savedX)) : 0.5;
        const gap = subtitleStep(styleYs, sizeList, mainSize, refH);
        out.push({
            key: "line" + index,
            text,
            x,
            y,
            size,
            color: box?.fg || sample?.color || lineColor,
            box,
            outline: box ? 0 : preview.titleOutline,
            outlineColor: preview.titleOutlineColor,
            wordArt: box ? "" : preview.titleWordArt,
        });
        cursor = y + lineBlockHeightNorm(text, size, refH) + gap;
    }
    const innerMax = refW * 0.84;
    let minScale = 1;
    for (const layer of out) {
        const need = visualWidthText(layer.text) * 1.12 * layer.size;
        if (need > innerMax && need > 0) minScale = Math.min(minScale, innerMax / need);
    }
    if (minScale < 1) {
        for (const layer of out) {
            layer.size = Math.max(16, Math.round(layer.size * minScale));
        }
    }
    return out;
};

const layers = computed(() => {
    const preview = parsed.value;
    const written = keepTitleSlots((props.lineTexts || []).map((item) => String(item || "")));
    if (written.some(Boolean)) return stackLines(written, preview, isHorizontal.value);
    const fromSaved = Array.isArray(preview.titleLines)
        ? preview.titleLines.map((item: any) => String(item?.text || "").trim()).filter(Boolean)
        : [];
    const samples = fromSaved.length
        ? fromSaved
        : [...(props.titles || []), ...(props.subTitles || [])].map((item) => String(item || "").trim()).filter(Boolean);
    if (samples.length) return stackLines(samples, preview, isHorizontal.value);
    return stackLines([props.name || "标题示例"], preview, isHorizontal.value);
});

const sizeOf = (large: boolean) => {
    if (large) return isHorizontal.value ? { width: 640, height: 360 } : { width: 270, height: 480 };
    if (props.size === "live") {
        // 和爆款玩法等混剪页一样，用固定卡片画布，不要铺满右侧
        return isHorizontal.value ? { width: 420, height: 236 } : { width: 200, height: 356 };
    }
    return isHorizontal.value ? { width: 232, height: 131 } : { width: 92, height: 164 };
};

const frameStyle = (large: boolean) => {
    const size = sizeOf(large);
    const bg = String(parsed.value.bg || "linear-gradient(160deg,#4a5568,#1a202c)");
    const style: Record<string, string> = {
        width: `${size.width}px`,
        height: `${size.height}px`,
        backgroundColor: "#1a202c",
        backgroundSize: "cover",
        backgroundPosition: "center",
    };
    if (bg.includes("gradient") || bg.startsWith("url(")) style.backgroundImage = bg;
    else style.backgroundColor = bg;
    return style;
};

const lineStyle = (layer: any, large: boolean) => {
    const frame = sizeOf(large);
    const refH = isHorizontal.value ? 1080 : 1920;
    const text = String(layer.text || "");
    const font = Math.max(8, Math.round((Number(layer.size) || 48) * (frame.height / refH)));
    const padX = Math.max(8, Math.round(font * 0.28));
    const padY = Math.max(4, Math.round(font * 0.16));
    const margin = frame.width * 0.04;
    const maxBox = frame.width - margin * 2;
    const glyph = visualWidthText(text) * 1.12;
    const boxW = Math.min(maxBox, glyph * font + padX * 2);
    const center = Math.min(0.94, Math.max(0.06, Number(layer.x) || 0.5)) * frame.width;
    let left = center - boxW / 2;
    left = Math.max(margin, Math.min(left, frame.width - margin - boxW));
    const box = layer.box && typeof layer.box === "object" && layer.box.bg ? layer.box : null;
    const y = Math.max(0, Number(layer.y) || 0);
    const art: Record<string, string> = {
        white_grad: "#FFFFFF",
        red_grad: "#E02020",
        blue_grad: "#2A62F6",
        yellow_grad: "#FFB000",
        random_grad: "#5B4BFF",
    };
    const textColor = box?.fg || layer.color || "#FFFFFF";
    const pill = box?.bg || art[layer.wordArt] || "";
    const strokeColor = !pill && Number(layer.outline) > 0 ? layer.outlineColor : "";
    const hairline = strokeColor
        ? ["-1px 0", "1px 0", "0 -1px", "0 1px"].map((offset) => `${offset} 0 ${strokeColor}`).join(",")
        : "";
    return {
        top: `${y * 100}%`,
        left: `${left}px`,
        maxWidth: `${maxBox}px`,
        fontSize: `${font}px`,
        color: textColor,
        backgroundColor: pill || "transparent",
        padding: pill ? `${padY}px ${padX}px` : "0",
        borderRadius: pill ? "8px" : "0",
        textShadow: hairline || "none",
    };
};

const openLarge = () => {
    if (props.size === "thumb") visible.value = true;
};
</script>

<style scoped>
.cm-preview {
    display: inline-flex;
}
.cm-frame {
    position: relative;
    overflow: hidden;
    border-radius: 10px;
}
.cm-line {
    position: absolute;
    z-index: 1;
    box-sizing: content-box;
    width: max-content;
    text-align: center;
    font-weight: 700;
    line-height: 1.25;
    white-space: nowrap;
    word-break: keep-all;
    overflow: hidden;
}
.cm-badge {
    position: absolute;
    top: 6px;
    right: 6px;
    z-index: 2;
    padding: 1px 8px;
    border-radius: 999px;
    background: rgba(0, 0, 0, 0.45);
    color: #fff;
    font-size: 11px;
    line-height: 18px;
}
</style>

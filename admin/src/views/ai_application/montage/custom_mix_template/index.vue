<template>
    <div>
        <el-card class="!border-none" shadow="never">
            <el-alert
                type="info"
                :closable="false"
                show-icon
                title="标题 1 行，副标题最多 19 行，合计最多 20 行，与小程序一致。这些是预览文案。用户出片时可少填。新建后默认下架，确认预览后再上架。"
                class="mb-4" />
            <el-form class="mb-[-16px]" :model="queryParams" :inline="true">
                <el-form-item label="名称">
                    <el-input
                        v-model="queryParams.name"
                        class="w-[220px]"
                        clearable
                        placeholder="模板名称"
                        @keyup.enter="resetPage" />
                </el-form-item>
                <el-form-item label="状态">
                    <el-select v-model="queryParams.status" class="!w-[140px]" clearable @change="resetPage">
                        <el-option label="全部" value="" />
                        <el-option label="已上架" value="1" />
                        <el-option label="已下架" value="0" />
                    </el-select>
                </el-form-item>
                <el-form-item>
                    <el-button type="primary" @click="resetPage">查询</el-button>
                    <el-button @click="resetParams">重置</el-button>
                </el-form-item>
            </el-form>
        </el-card>
        <el-card class="!border-none mt-4" shadow="never">
            <el-button type="primary" class="mb-4" @click="openBuilder()">新建模板</el-button>
            <el-table v-loading="pager.loading" :data="pager.lists" size="large">
                <el-table-column label="预览" width="184">
                    <template #default="{ row }">
                        <div :style="thumbFrame(row)">
                            <div v-for="(line, index) in thumbLines(row)" :key="index" :style="thumbLineStyle(row, line)">
                                {{ line.text }}
                            </div>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="名称" prop="name" min-width="140" show-overflow-tooltip />
                <el-table-column label="画幅" width="120" align="center">
                    <template #default="{ row }">{{ row.horizontal ? "横版" : "竖版" }}</template>
                </el-table-column>
                <el-table-column label="分辨率" prop="resolution" width="130" align="center" />
                <el-table-column label="排序" width="200" align="center">
                    <template #default="{ row }">
                        <el-input-number
                            :model-value="row.sort"
                            class="!w-[150px]"
                            :min="0"
                            @change="(value: number | undefined) => handleSort(row, value)" />
                    </template>
                </el-table-column>
                <el-table-column label="上架" width="120" align="center">
                    <template #default="{ row }">
                        <el-switch :model-value="row.status === 1" @change="handleStatus(row)" />
                    </template>
                </el-table-column>
                <el-table-column label="操作" width="160" fixed="right">
                    <template #default="{ row }">
                        <el-button link type="primary" @click="openBuilder(row.id)">编辑</el-button>
                        <el-button link type="danger" @click="handleDelete(row)">删除</el-button>
                    </template>
                </el-table-column>
            </el-table>
            <div class="flex justify-end mt-4">
                <pagination v-model="pager" @change="getLists" />
            </div>
        </el-card>
        <builder v-model="showBuilder" :editing-id="editingId" @saved="getLists" />
    </div>
</template>

<script setup lang="ts">
import { reactive, ref } from "vue"
import feedback from "@/utils/feedback"
import { usePaging } from "@/hooks/usePaging"
import {
    changeCustomMixTemplateStatus,
    deleteCustomMixTemplate,
    getCustomMixTemplateLists,
    updateCustomMixTemplateSort
} from "@/api/ai_application/digital_human/custom_mix_template"
import Builder from "./components/builder.vue"
import { layoutNewsLines, normalizeBuilder, templatePreviewTexts } from "./presets"

const queryParams = reactive({ name: "", status: "" })

const thumbSize = (row: any) => (row.horizontal ? { width: 168, height: 94 } : { width: 96, height: 168 })

const thumbFrame = (row: any) => {
    const size = thumbSize(row)
    const bg = String(row?.preview?.bg || "linear-gradient(160deg,#4a5568,#1a202c)")
    const image = bg.startsWith("url(") || bg.includes("gradient") ? bg : "none"
    return {
        position: "relative",
        overflow: "hidden",
        borderRadius: "8px",
        width: `${size.width}px`,
        height: `${size.height}px`,
        backgroundColor: bg.startsWith("#") ? bg : "#1a202c",
        backgroundImage: image,
        backgroundSize: "cover",
        backgroundPosition: "center"
    }
}

const thumbLines = (row: any) => {
    const preview = row?.preview || {}
    if (Array.isArray(preview.titleLines) && preview.titleLines.length) return preview.titleLines
    if (row?.builder) {
        const state = normalizeBuilder(row.builder)
        return layoutNewsLines({
            texts: templatePreviewTexts(state),
            sizes: [state.titleStyle.fontSize, ...state.subHeads.map((item) => item.fontSize)],
            xs: [state.titleX, ...state.subHeads.map((item) => item.x)],
            ys: [state.titleY, ...state.subHeads.map((item) => item.y)],
            titleY: state.titleY,
            fontSize: state.titleStyle.fontSize,
            horizontal: !!row.horizontal,
            mode: state.titleStyle.box === "alt" ? "alt" : "solid",
            color: state.titleStyle.color,
            subtitleColor: state.subtitle.color,
            boxKey: state.titleStyle.box,
            outline: state.titleStyle.outline,
            outlineColor: state.titleStyle.outlineColor,
            wordArt: state.titleStyle.wordArt
        })
    }
    return [
        {
            text: preview.titleText || row.name || "标题示例",
            x: 0.5,
            y: 0.08,
            size: 72,
            color: preview.titleColor || "#FFFFFF",
            box: preview.titleBox || null
        }
    ]
}

const thumbLineStyle = (row: any, line: any) => {
    const frame = thumbSize(row)
    const refH = row.horizontal ? 1080 : 1920
    const rawX = Number(line?.x)
    const x = Number.isFinite(rawX) && rawX >= 0.06 ? Math.min(0.94, rawX) : 0.5
    const y = Math.min(0.9, Math.max(0.02, Number(line?.y) || 0.08))
    const font = Math.max(6, Math.round(Number(line?.size || 72) * (frame.height / refH)))
    const fill = line?.box?.bg || ""
    return {
        position: "absolute",
        top: `${y * 100}%`,
        left: `${x * 100}%`,
        transform: "translateX(-50%)",
        maxWidth: "88%",
        overflow: "hidden",
        textOverflow: "ellipsis",
        whiteSpace: "nowrap",
        fontSize: `${font}px`,
        lineHeight: "1.15",
        fontWeight: "700",
        color: line?.box?.fg || line?.color || "#FFFFFF",
        background: fill || "transparent",
        padding: fill ? "1px 4px" : "0",
        borderRadius: fill ? "3px" : "0",
        boxSizing: "border-box"
    }
}
const { pager, getLists, resetPage, resetParams } = usePaging({
    fetchFun: getCustomMixTemplateLists,
    params: queryParams
})
const showBuilder = ref(false)
const editingId = ref<number>()

const openBuilder = (id?: number) => {
    editingId.value = id
    showBuilder.value = true
}

const handleStatus = async (row: any) => {
    const next = row.status === 1 ? 0 : 1
    await changeCustomMixTemplateStatus({ id: row.id, status: next })
    getLists()
}

const handleSort = async (row: any, value?: number) => {
    if (value === undefined) return
    await updateCustomMixTemplateSort({ id: row.id, sort: value })
    getLists()
}

const handleDelete = async (row: any) => {
    await feedback.confirm(`确定删除「${row.name}」吗？已生成的成片不会删除。`)
    await deleteCustomMixTemplate({ id: row.id })
    getLists()
}

getLists()
</script>

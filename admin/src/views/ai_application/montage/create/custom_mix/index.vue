<template>
    <div>
        <el-card class="!border-none" shadow="never">
            <el-form class="mb-[-16px]" :model="queryParams" :inline="true">
                <el-form-item label="用户">
                    <el-input
                        class="w-[180px]"
                        v-model="queryParams.nickname"
                        placeholder="用户昵称"
                        clearable
                        @keyup.enter="resetPage" />
                </el-form-item>
                <el-form-item label="模板">
                    <el-input
                        class="w-[180px]"
                        v-model="queryParams.template_name"
                        placeholder="模板名称"
                        clearable
                        @keyup.enter="resetPage" />
                </el-form-item>
                <el-form-item label="视频名称">
                    <el-input
                        class="w-[180px]"
                        v-model="queryParams.name"
                        placeholder="视频名称"
                        clearable
                        @keyup.enter="resetPage" />
                </el-form-item>
                <el-form-item label="状态">
                    <el-select
                        class="!w-[140px]"
                        v-model="queryParams.status"
                        placeholder="全部"
                        clearable
                        :empty-values="[undefined, null]"
                        @change="resetPage">
                        <el-option label="全部" value="" />
                        <el-option label="生成中" value="0" />
                        <el-option label="成功" value="3" />
                        <el-option label="失败" value="2" />
                    </el-select>
                </el-form-item>
                <el-form-item label="创作时间">
                    <daterange-picker
                        v-model:startTime="queryParams.start_time"
                        v-model:endTime="queryParams.end_time" />
                </el-form-item>
                <el-form-item>
                    <el-button type="primary" @click="resetPage">查询</el-button>
                    <el-button @click="resetParams">重置</el-button>
                </el-form-item>
            </el-form>
        </el-card>
        <el-card class="!border-none mt-4" shadow="never">
            <el-table size="large" v-loading="pager.loading" :data="pager.lists" row-key="id">
                <el-table-column label="ID" prop="id" min-width="70" />
                <el-table-column label="创建用户" prop="nickname" min-width="120" show-overflow-tooltip />
                <el-table-column label="模板" prop="template_name" min-width="140" show-overflow-tooltip />
                <el-table-column label="视频名称" prop="name" min-width="160" show-overflow-tooltip />
                <el-table-column label="标题" prop="msg" min-width="220" show-overflow-tooltip />
                <el-table-column label="状态" min-width="100">
                    <template #default="{ row }">
                        <el-tag v-if="row.status == 3" type="success">成功</el-tag>
                        <el-tag v-else-if="row.status == 2" type="danger">失败</el-tag>
                        <el-tag v-else type="warning">生成中</el-tag>
                    </template>
                </el-table-column>
                <el-table-column label="时长(秒)" min-width="90">
                    <template #default="{ row }">{{ row.duration || "-" }}</template>
                </el-table-column>
                <el-table-column label="消耗算力" prop="video_token" min-width="110">
                    <template #default="{ row }">{{ row.video_token || 0 }}</template>
                </el-table-column>
                <el-table-column label="成片" min-width="80">
                    <template #default="{ row }">
                        <el-button v-if="row.video_url" type="primary" link @click="handlePreview(row.video_url)">
                            预览
                        </el-button>
                        <span v-else>-</span>
                    </template>
                </el-table-column>
                <el-table-column label="失败原因" prop="remark" min-width="160" show-overflow-tooltip />
                <el-table-column label="创建时间" min-width="170">
                    <template #default="{ row }">
                        {{ row.create_time ? timeFormat(row.create_time, "yyyy-mm-dd hh:MM:ss") : "-" }}
                    </template>
                </el-table-column>
            </el-table>
            <div class="flex justify-end mt-4">
                <pagination v-model="pager" @change="getLists" />
            </div>
        </el-card>

        <el-dialog v-model="showPreview" width="420px" title="成片预览" destroy-on-close align-center>
            <video v-if="previewUrl" :src="previewUrl" controls autoplay class="w-full rounded-lg bg-black max-h-[600px]" />
        </el-dialog>
    </div>
</template>
<script lang="ts" setup>
import { getCustomMixRecordLists } from "@/api/ai_application/digital_human/custom_mix_record";
import { usePaging } from "@/hooks/usePaging";
import { timeFormat } from "@/utils/util";

const queryParams = reactive({
    nickname: "",
    template_name: "",
    name: "",
    status: "",
    start_time: "",
    end_time: "",
});

const { pager, getLists, resetPage, resetParams } = usePaging({
    fetchFun: getCustomMixRecordLists,
    params: queryParams,
});

const showPreview = ref(false);
const previewUrl = ref("");
const handlePreview = (url: string) => {
    previewUrl.value = url;
    showPreview.value = true;
};

getLists();
</script>

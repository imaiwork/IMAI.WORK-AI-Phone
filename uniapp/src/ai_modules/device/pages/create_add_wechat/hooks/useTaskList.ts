// ============================================================
// hooks/useTaskList.ts  —  Step1 线索任务列表管理（上传文件 / 从获客任务选择）
// ============================================================
import config from "@/config";
import { chooseFile } from "@/components/file-upload/choose-file";
import { uploadFile } from "@/api/app";
import { getCustomerLeadClues } from "@/api/device";
import { useCopy } from "@/hooks/useCopy";
import { ClueSourceEnum } from "@/ai_modules/device/enums";
import type { AddFriendFormData } from "./types";

export function useTaskList(formData: AddFriendFormData) {
    const { copy } = useCopy();

    const taskList = ref<any[]>([]);
    const uploadMaterialList = ref<any[]>([]);
    const showUploadProgress = ref(false);

    const progressCallback = (progress: number, options: { tempFilePath: string }) => {
        const idx = uploadMaterialList.value.findIndex((m) => m.tempFilePath === options.tempFilePath);
        if (idx !== -1) {
            uploadMaterialList.value[idx] = { ...uploadMaterialList.value[idx], progress };
        }
    };

    const handleDeleteTask = (index: number) => {
        taskList.value.splice(index, 1);
    };

    const handleAddTask = () => {
        const itemList = [
            "复制模版链接",
            "从聊天记录中选择文件（需要符合模板）",
            "从获客任务中选择线索",
            "从抖音获客任务中选择线索",
            "从抖音评论区获客任务中选择线索",
            "从客资线索中动态获取",
        ];

        uni.showActionSheet({
            itemList,
            success: async (res) => {
                if (res.tapIndex === 0) {
                    copy(config.baseUrl + "static/file/template/wechatidcsv.csv");
                } else if (res.tapIndex === 1) {
                    try {
                        uploadMaterialList.value = [];
                        const { tempFiles } = await chooseFile({
                            type: "file",
                            extension: ["csv", "xlsx"],
                            count: 1,
                        });
                        const fileList = tempFiles.filter((f) => {
                            if (f.size > 20 * 1024 * 1024) {
                                uni.$u.toast("文件大小不能超过20M");
                                return false;
                            }
                            return true;
                        });
                        if (!fileList.length) return;

                        uploadMaterialList.value = fileList;
                        showUploadProgress.value = true;

                        for (const item of uploadMaterialList.value) {
                            const fileRes: any = await uploadFile("file", { filePath: item.path }, (progress) =>
                                progressCallback(progress, item),
                            );
                            if (formData.source !== ClueSourceEnum.FILE) formData.source = ClueSourceEnum.FILE;
                            taskList.value.length = 0;
                            taskList.value.push({
                                url: fileRes.uri,
                                name: item.name,
                                size: item.size,
                                file_type: 1,
                            });
                        }
                        if (uploadMaterialList.value.every((m) => m.progress === 100)) {
                            showUploadProgress.value = false;
                        }
                    } catch (error: any) {
                        uni.$u.toast(error);
                        uploadMaterialList.value = [];
                        showUploadProgress.value = false;
                    }
                } else if (res.tapIndex === 2) {
                    uni.navigateTo({
                        url: `/ai_modules/device/pages/wechat_clue/wechat_clue?source=${ClueSourceEnum.AUTO_CLUE}`,
                    });
                } else if (res.tapIndex === 3) {
                    uni.navigateTo({
                        url: `/ai_modules/device/pages/wechat_clue/wechat_clue?source=${ClueSourceEnum.DY_SEARCH}`,
                    });
                } else if (res.tapIndex === 4) {
                    uni.navigateTo({
                        url: `/ai_modules/device/pages/wechat_clue/wechat_clue?source=${ClueSourceEnum.DY_COMMENT_LEADS}`,
                    });
                } else if (res.tapIndex === 5) {
                    if (formData.source !== ClueSourceEnum.CUSTOMER_LEADS) {
                        formData.source = ClueSourceEnum.CUSTOMER_LEADS;
                        formData.fileurl = "";
                        taskList.value = [];
                    }
                    if (!taskList.value.length) {
                        taskList.value.push({
                            name: "客资线索（动态获取）",
                            file_type: 2,
                            source: ClueSourceEnum.CUSTOMER_LEADS,
                            total: 0,
                            added: 0,
                        });
                    }
                    try {
                        const stats = await getCustomerLeadClues();
                        const card = taskList.value[0];
                        if (card) {
                            card.total = Number(stats?.clue_total) || 0;
                            card.added = Number(stats?.added_count) || 0;
                        }
                    } catch (error) {
                        console.log(error);
                    }
                }
            },
            fail: (err) => console.log(err),
        });
    };

    return {
        taskList,
        uploadMaterialList,
        showUploadProgress,
        handleAddTask,
        handleDeleteTask,
    };
}

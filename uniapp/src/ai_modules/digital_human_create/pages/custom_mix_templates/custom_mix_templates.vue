<template>
    <view class="min-h-screen bg-[#f6f7f9] px-[24rpx] py-[24rpx]">
        <view class="mb-[24rpx] text-[32rpx] font-bold">选择模板</view>
        <view v-if="!templates.length" class="text-[26rpx] text-[#6b7280]">站长还没有上架模板</view>
        <view
            v-for="item in templates"
            :key="item.id"
            class="mb-[20rpx] flex items-center gap-[20rpx] rounded-[16rpx] bg-white p-[24rpx]"
            @click="openCreate(item.id)">
            <custom-mix-preview
                :preview="item.preview"
                :name="item.name"
                :titles="item.titles"
                :sub-titles="item.sub_titles"
                :horizontal="item.horizontal" />
            <view class="min-w-0 flex-1">
                <view class="text-[30rpx] font-medium">{{ item.name }}</view>
                <view class="mt-[8rpx] text-[24rpx] text-[#6b7280]">
                    {{ item.horizontal ? "横版" : "竖版" }} · {{ item.resolution }}
                </view>
                <view class="mt-[12rpx] text-[24rpx] text-[#374151]">
                    默认 {{ (item.preview?.titleLines || item.titles || []).length || 1 }} 行标题，出片时自己填写
                </view>
            </view>
        </view>
    </view>
</template>

<script setup lang="ts">
import { ref } from "vue"
import { onShow } from "@dcloudio/uni-app"
import { getCustomMixTemplates } from "@/api/digital_human"
import CustomMixPreview from "@/ai_modules/digital_human_create/components/custom-mix-preview.vue"

const templates = ref<any[]>([])

const load = async () => {
    const res: any = await getCustomMixTemplates()
    templates.value = Array.isArray(res) ? res : res?.lists || []
}

const openCreate = (id: number) => {
    uni.navigateTo({
        url: `/ai_modules/digital_human_create/pages/custom_mix_create/custom_mix_create?id=${id}`
    })
}

onShow(load)
</script>

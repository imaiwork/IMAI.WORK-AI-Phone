import request from "@/utils/request";

export function getCustomMixRecordLists(params: any) {
    return request.get({ url: "/custom_mix.task/lists", params });
}

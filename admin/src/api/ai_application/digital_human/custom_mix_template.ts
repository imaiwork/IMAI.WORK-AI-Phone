import request from "@/utils/request";

export function getCustomMixTemplateLists(params: any) {
    return request.get({ url: "/custom_mix.template/lists", params });
}

export function getCustomMixTemplateDetail(params: { id: number }) {
    return request.get({ url: "/custom_mix.template/detail", params });
}

export function saveCustomMixTemplate(params: any) {
    return request.post({ url: "/custom_mix.template/save", params });
}

export function deleteCustomMixTemplate(params: { id: number }) {
    return request.post({ url: "/custom_mix.template/delete", params });
}

export function changeCustomMixTemplateStatus(params: { id: number; status: number }) {
    return request.post({ url: "/custom_mix.template/changeStatus", params });
}

export function updateCustomMixTemplateSort(params: { id: number; sort: number }) {
    return request.post({ url: "/custom_mix.template/updateSort", params });
}

export function getCustomMixTemplateEnums() {
    return request.get({ url: "/custom_mix.template/enums" });
}

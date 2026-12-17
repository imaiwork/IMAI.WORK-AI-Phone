export function getSquareBrowse(params?: {
    group_id?: number;
    kind?: number;
    page_no?: number;
    page_size?: number;
}) {
    return $request.get({ url: "/square.square/lists", params });
}

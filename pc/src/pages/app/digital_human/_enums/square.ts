export enum SquareKindEnum {
    VIDEO = 1,
    IMAGE = 2,
}

export const mapSquareAssets = (rows: any[]) =>
    (rows || [])
        .map((item) => {
            const isVideo = Number(item.kind) === SquareKindEnum.VIDEO;
            const url = String(item.url || item.file_url || "");
            if (!url) return null;
            return {
                id: item.id,
                name: item.name,
                url,
                pic: String(item.cover_url || item.thumbnail_url || (isVideo ? "" : url)),
                type: isVideo ? "video" : "image",
                duration: Number(item.duration_sec ?? item.duration ?? 0),
                source: "square",
            };
        })
        .filter(Boolean) as Array<{
        id: number;
        name: string;
        url: string;
        pic: string;
        type: "video" | "image";
        duration: number;
        source: string;
    }>;

/**
 * 微信小程序隐私协议闸门。
 *
 * manifest 的 mp-weixin.__usePrivacyCheck__ 已开启：调用相册/相机等隐私接口前必须先让用户
 * 同意《用户隐私保护指引》，否则原生接口直接失败，fail 回调只有一句英文：
 *   - `api scope is not declared in the privacy agreement`：后台没声明该接口对应的隐私类型
 *   - `privacy permission is not authorized`：用户还没同意
 * 用户看不懂，运营也分不清是配置问题还是用户拒绝。
 *
 * 本工具统一两件事：调接口前走官方授权弹窗；把隐私类失败归一成中文提示。
 */

/** 微信「后台未声明隐私类型」的 errno */
export const PRIVACY_ERRNO = 112;

/** 对客提示：只放在错误对象里，界面改走官方授权弹窗或声明说明，不再用这句 toast 把页面挡住 */
export const PRIVACY_TIP = "请先同意《用户隐私保护指引》";

export interface PrivacyError {
    errMsg: string;
    errno: number;
    privacy: true;
}

/** 是否隐私相关失败：errno 112 / 原生 errMsg 含 privacy / 本工具自己 reject 的标记 */
export const isPrivacyError = (err?: any): boolean => {
    if (!err) return false;
    if (err.privacy === true || err.errno === PRIVACY_ERRNO) return true;
    return /privacy/i.test(String(err.errMsg || ""));
};

export const privacyError = (): PrivacyError => ({
    errMsg: PRIVACY_TIP,
    errno: PRIVACY_ERRNO,
    privacy: true
});

/**
 * 微信编译器只给源码里出现过的 `wx` 注入全局。只写 globalThis.wx 时，运行时拿不到接口，
 * 授权弹窗不会出现，选相册失败后只剩一句 toast。
 */
const getWxApi = (): any => {
    // #ifdef MP-WEIXIN
    if (typeof wx !== "undefined") {
        return wx;
    }
    // #endif
    const uniApi = (globalThis as any)?.uni;
    if (uniApi && typeof uniApi.requirePrivacyAuthorize === "function") {
        return uniApi;
    }
    return (globalThis as any)?.wx;
};

/** errno 112，或文案写明接口没写进隐私协议：同意也没用，要去公众平台补声明 */
export const isPrivacyNotDeclared = (err?: any): boolean => {
    if (!err) return false;
    if (Number(err.errno) === PRIVACY_ERRNO) return true;
    return /not declared|未声明/i.test(String(err.errMsg || ""));
};

let privacyGuideVisible = false;

const openPrivacyContract = (wxApi: any) => {
    if (typeof wxApi?.openPrivacyContract === "function") {
        wxApi.openPrivacyContract({});
    }
};

const showPrivacyGuide = (notDeclared: boolean) => {
    if (privacyGuideVisible) return;
    privacyGuideVisible = true;
    const wxApi = getWxApi();
    uni.showModal({
        title: notDeclared ? "需完善隐私保护指引" : "需要同意隐私保护指引",
        content: notDeclared
            ? "上传相册前，要在微信公众平台把《用户隐私保护指引》补充完整，并声明「选中的照片或视频信息」。声明生效后即可从相册选择。"
            : "上传素材前需要先同意《用户隐私保护指引》。",
        confirmText: "查看指引",
        complete: () => {
            privacyGuideVisible = false;
        },
        success: (res) => {
            if (res.confirm) openPrivacyContract(wxApi);
        }
    });
};

/**
 * 选相册失败后的说明。
 * 还没同意：拉起微信官方授权弹窗，用户可以点同意。
 * 后台没声明相册：官方弹窗不会出现，改说明要去公众平台补声明。
 */
export const explainPrivacyFailure = (err?: any): void => {
    if (isPrivacyNotDeclared(err)) {
        showPrivacyGuide(true);
        return;
    }
    const wxApi = getWxApi();
    if (typeof wxApi?.requirePrivacyAuthorize !== "function") {
        showPrivacyGuide(false);
        return;
    }
    wxApi.requirePrivacyAuthorize({
        fail: () => showPrivacyGuide(false)
    });
};

/**
 * 调隐私接口前确保用户已同意隐私协议。
 * 返回 false 表示未同意（已弹过引导，调用方不要再弹通用错误）。
 * 非小程序端、或基础库 < 2.32.3 没有该 API 时直接放行。
 */
export const ensurePrivacyAuthorized = (): Promise<boolean> => {
    // #ifdef MP-WEIXIN
    return new Promise<boolean>((resolve) => {
        const wxApi = getWxApi();
        const requestAuthorize = () => {
            if (typeof wxApi?.requirePrivacyAuthorize !== "function") {
                resolve(true);
                return;
            }
            wxApi.requirePrivacyAuthorize({
                success: () => resolve(true),
                fail: () => {
                    showPrivacyGuide(false);
                    resolve(false);
                }
            });
        };
        if (typeof wxApi?.getPrivacySetting !== "function") {
            requestAuthorize();
            return;
        }
        wxApi.getPrivacySetting({
            success: (res: { needAuthorization?: boolean }) => {
                if (!res?.needAuthorization) {
                    resolve(true);
                    return;
                }
                requestAuthorize();
            },
            fail: () => requestAuthorize()
        });
    });
    // #endif
    // #ifndef MP-WEIXIN
    return Promise.resolve(true);
    // #endif
};

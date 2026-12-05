import createAxios from '/@/utils/axios'

export const url = '/admin/track.Analysis/'

/** 总览漏斗：卡片 + 按日趋势 + 域名/渠道下拉选项 */
export function overview(params: TTrackQuery = {}) {
    return createAxios({ url: url + 'overview', method: 'get', params })
}

/** 页面分析：PV/UV/平均停留/退出率 */
export function pageStats(params: TTrackQuery & { keyword?: string; sort?: string } = {}) {
    return createAxios({ url: url + 'page', method: 'get', params })
}

/** 功能使用：事件次数/触达访客/触达用户 */
export function featureStats(params: TTrackQuery & { keyword?: string } = {}) {
    return createAxios({ url: url + 'feature', method: 'get', params })
}

/** 登录分析：次数分布 + 多次登录用户 + 登录明细 */
export function loginStats(params: TTrackQuery & { keyword?: string; success?: string; multi_page?: number; detail_page?: number } = {}) {
    return createAxios({ url: url + 'login', method: 'get', params })
}

/** 行为明细：按 vid / user_no / 用户ID 还原访问路径 */
export function behaviorDetail(params: { keyword?: string; sid?: string } = {}) {
    return createAxios({ url: url + 'detail', method: 'get', params })
}

/** 付费用户画像：谁付了钱、付了多少、钱花在哪 */
export function paidUsers(params: TTrackQuery & { keyword?: string } = {}) {
    return createAxios({ url: url + 'paid', method: 'get', params })
}

/** 单用户流水明细：充值 + 每一笔消费 */
export function userWallet(params: { keyword?: string; user_id?: number; page?: number; limit?: number } = {}) {
    return createAxios({ url: url + 'wallet', method: 'get', params })
}

/** 流量来源：按平台 / 推广链接 / 渠道 / 域名 / 来源站汇总 */
export function trafficStats(params: TTrackQuery & { dim?: string } = {}) {
    return createAxios({ url: url + 'traffic', method: 'get', params })
}

/** 代理数据：按代理汇总注册 / 付费 / 订阅 */
export function agentStats(params: TTrackQuery = {}) {
    return createAxios({ url: url + 'agents', method: 'get', params })
}

/** 域名访问：按域名汇总 PV / UV / 独立 IP + 按日趋势 */
export function visitDomainStats(params: TTrackQuery = {}) {
    return createAxios({ url: url + 'visitDomain', method: 'get', params })
}

/** 流量来源构成：直接 / 代理 / 外链 / 搜索 / 社交 …（按会话） */
export function sourceMix(params: TTrackQuery = {}) {
    return createAxios({ url: url + 'sourceMix', method: 'get', params })
}

type TTrackQuery = {
    start?: string
    end?: string
    domain?: string
    channel?: string
    page?: number
    limit?: number
}

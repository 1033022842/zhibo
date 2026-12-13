<template>
  <div class="live-room-page">
    <video
      ref="videoEl"
      class="player"
      :poster="posterUrl"
      muted
      preload="auto"
      x5-video-player-type="h5-page"
      :x5-video-player-fullscreen="false"
      :webkit-playsinline="true"
      :x5-playsinline="true"
      :playsinline="true"
      :fullscreen="false"
      autoplay
    >
      <p>Video unavailable</p>
    </video>

    <video
      v-if="effectVideo.show"
      ref="effectVideoEl"
      class="effect-video"
      :src="effectVideo.url"
      muted
      :playsinline="true"
      :webkit-playsinline="true"
      :x5-playsinline="true"
      autoplay
      @ended="onEffectVideoEnded"
      @error="onEffectVideoEnded"
    ></video>

    <div class="overlay">
      <div class="top-bar">
        <div class="badges">
          <span class="pill hot">{{ badgeText }}</span>
          
          <span v-if="privilegeActive" class="pill privilege">{{ privilegeBadgeText }}</span>
        </div>
        <button class="close-btn" type="button" @click="goBack">Back</button>
      </div>
      <div v-if="privilegeToast" class="privilege-toast">{{ privilegeToast }}</div>

      <div v-if="loading" class="center-tip">Loading room…</div>
      <div v-else-if="error" class="center-tip error">{{ error }}</div>

      <template v-else-if="room">
        <div class="playback-banner" :class="playModeBannerClass">
          <span class="mode-chip">{{ playModeTitle }}</span>
          <span class="mode-copy">{{ playModeDescription }}</span>
        </div>

        <div class="right-panel">
          <div class="metric">
            <span>Online</span>
            <strong>{{ onlineText }}</strong>
          </div>
          <div class="metric">
            <span>Likes</span>
            <strong>{{ likeText }}</strong>
          </div>
          <div class="metric">
            <span>Mode</span>
            <strong>{{ modeText }}</strong>
          </div>
        </div>

        <div class="bottom-panel">
          <div class="comments">
            <div class="comment notice">Welcome to {{ room.title }}</div>
            <div class="comment ws-status" :class="`is-${wsState}`">{{ wsStatusText }}</div>
            <div
              v-for="item in chatMessages"
              :key="item.id"
              class="comment"
              :class="{ notice: item.kind !== 'chat', gift: item.kind === 'gift' }"
            >
              <template v-if="item.kind === 'chat'">
                <span class="comment-author">{{ item.nickname }}:</span>
                <span>{{ item.content }}</span>
              </template>
              <template v-else-if="item.kind === 'gift'">
                <span class="comment-author">{{ item.nickname }}</span>
                <span>{{ item.content }}</span>
              </template>
              <template v-else>{{ item.content }}</template>
            </div>
          </div>

          <div v-if="giftList.length > 0" class="gift-row">
            <button
              v-for="gift in giftList"
              :key="gift.gift_id"
              class="gift-chip"
              type="button"
              :class="{ active: sendingGiftId === gift.gift_id }"
              :disabled="!canSendGift || sendingGiftId !== null"
              @click="sendGift(gift)"
            >
              <span class="gift-name">{{ gift.name }}</span>
              <span class="gift-price">{{ gift.price }}{{ giftCurrencyName }}</span>
            </button>
          </div>

          <div class="room-meta">
            <div class="meta-row">
              <img class="avatar" :src="avatarUrl" alt="" />
              <div class="host-name">{{ personaName }}</div>
              <input
                v-model.trim="chatDraft"
                class="chat-input"
                :class="{ disabled: !canSendChat }"
                :disabled="!canSendChat"
                :placeholder="chatPlaceholder"
                maxlength="80"
                @keydown.enter.prevent="sendChat"
              />
              <button class="send-btn" type="button" :disabled="!canSendChat || sendingChat" @click="sendChat">
                {{ sendingChat ? 'Sending' : 'Send' }}
              </button>
            </div>
          </div>
        </div>
      </template>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { _formatNumber, _notice } from '@/utils'
import { liveRoomDetail, type LiveGiftInfo, type LiveRoom } from '@/api/live'
import { createLivePlaybackController, type LivePlaybackMode } from '@/utils/livePlayer'
import { useBaseStore } from '@/store/pinia'
import { getAccessToken, isLoggedIn } from '@/utils/auth'

type WsState = 'idle' | 'connecting' | 'connected' | 'error'

interface ChatMessageItem {
  id: string
  kind: 'system' | 'chat' | 'gift'
  nickname: string
  content: string
}

const route = useRoute()
const router = useRouter()
const baseStore = useBaseStore()

const videoEl = ref<HTMLVideoElement | null>(null)
const effectVideoEl = ref<HTMLVideoElement | null>(null)
const room = ref<LiveRoom | null>(null)
const loading = ref(false)
const error = ref('')
const isMuted = ref(true)
const playbackMode = ref<LivePlaybackMode | ''>('')
const wsState = ref<WsState>('idle')
const chatDraft = ref('')
const sendingChat = ref(false)
const sendingGiftId = ref<number | null>(null)
const chatMessages = ref<ChatMessageItem[]>([])
const realtimeOnlineCount = ref<number | null>(null)
const realtimeLikeCount = ref<number | null>(null)
const privilegeActive = ref(false)
const privilegeExpireAt = ref(0)
const privilegeCountdown = ref(0)
const privilegeGiftName = ref('')
const privilegeToast = ref('')
const isTokenInvalid = ref(false)
const effectVideo = ref<{ show: boolean; url: string; timer: number | null }>({ show: false, url: '', timer: null })

let livePlaybackController: ReturnType<typeof createLivePlaybackController> | null = null
let ws: WebSocket | null = null
let heartbeatTimer: number | null = null
let reconnectTimer: number | null = null
let privilegeTimer: number | null = null
let playbackWatchdogTimer: number | null = null
let lastPausedTime = 0
let socketRoomId = 0
let socketManuallyClosed = false

const routeRoomId = computed(() => {
  const queryRoomId = Number(route.query.roomId || 0)
  if (queryRoomId > 0) return queryRoomId
  const routeDataRoomId = Number((baseStore.routeData as any)?.room_id || 0)
  return routeDataRoomId > 0 ? routeDataRoomId : 0
})

const posterUrl = computed(() => room.value?.cover_url || '')
const personaName = computed(() => room.value?.persona?.name || room.value?.title || 'Live room')
const avatarUrl = computed(() => room.value?.cover_url || '')
const currentNickname = computed(() => baseStore.userinfo.nickname || 'Viewer')
const badgeText = computed(() => room.value?.display?.badge_text || 'Live')
const giftList = computed(() => room.value?.gift_panel?.quick_gifts || [])
const giftCurrencyName = computed(() => room.value?.gift_panel?.currency_name || 'Tokens')
const onlineText = computed(() =>
  realtimeOnlineCount.value !== null
    ? normalizeCountText(realtimeOnlineCount.value, 'Online')
    : normalizeCountText(room.value?.display?.online_text, 'Online')
)
const likeText = computed(() =>
  realtimeLikeCount.value !== null
    ? normalizeCountText(realtimeLikeCount.value, 'Trending')
    : normalizeCountText(room.value?.display?.like_text, 'Trending')
)
const modeText = computed(() => {
  if (privilegeActive.value) return 'VIP'
  if (!room.value?.state?.mode) return 'Public'
  if (room.value.state.mode === 'public') return 'Public'
  if (room.value.state.mode === 'privilege') return 'VIP'
  if (room.value.state.mode === 'interaction') return 'Interactive'
  return room.value.state.mode
})
const privilegeBadgeText = computed(() => {
  if (!privilegeActive.value) return ''
  if (privilegeCountdown.value > 0) {
    return `VIP ${privilegeCountdown.value}s`
  }
  return 'VIP'
})
const playModeText = computed(() => {
  switch (playbackMode.value) {
    case 'webrtc':
      return 'WebRTC'
    case 'preview':
      return 'Preview'
    default:
      return ''
  }
})
const playModeTitle = computed(() => {
  if (playbackMode.value?.includes('hls')) return 'Live'
  switch (playbackMode.value) {
    case 'webrtc':
      return 'Playing · WebRTC'
    case 'preview':
      return 'Playing · Preview'
    default:
      return 'Connecting…'
  }
})
const wsStatusText = computed(() => {
  if (isTokenInvalid.value) {
    return 'Session expired. Please sign in again.'
  }
  switch (wsState.value) {
    case 'connecting':
      return 'Connecting to chat…'
    case 'connected':
      return 'Chat connected'
    case 'error':
      return 'Reconnecting to chat…'
    default:
      return room.value?.interaction?.allow_chat ? 'Connecting to chat' : 'Chat disabled'
  }
})
const canSendChat = computed(() => {
  return Boolean(room.value?.interaction?.allow_chat && wsState.value === 'connected' && routeRoomId.value > 0)
})
const canSendGift = computed(() => {
  return Boolean(room.value?.interaction?.allow_gift && wsState.value === 'connected' && routeRoomId.value > 0)
})
const chatPlaceholder = computed(() => {
  if (!room.value?.interaction?.allow_chat) return 'Chat disabled'
  if (wsState.value !== 'connected') return 'Connecting to chat…'
  return 'Say something…'
})
const playModeDescription = computed(() => {
  if (playbackMode.value?.includes('hls')) return room.value?.title || ''
  switch (playbackMode.value) {
    case 'webrtc':
      return 'Low latency'
    case 'preview':
      return 'Stream unavailable. Showing preview.'
    default:
      return 'Checking stream'
  }
})
const playModeBannerClass = computed(() => {
  switch (playbackMode.value) {
    case 'webrtc':
      return 'is-webrtc'
    case 'preview':
      return 'is-preview'
    default:
      return 'is-pending'
  }
})

function normalizeCountText(value: string | number | undefined, fallback: string) {
  if (value === undefined || value === null || value === '') return fallback
  if (typeof value === 'string') return value
  return _formatNumber(value) ?? String(value)
}

function createTraceId(prefix: string) {
  return `${prefix}_${Date.now()}_${Math.random().toString(16).slice(2, 8)}`
}

function buildWsUrl() {
  // 同源 /ws（nginx 反代到 ws-webman:8788），兼容 CDN/反代场景，不再硬编码端口
  const protocol = window.location.protocol === 'https:' ? 'wss' : 'ws'
  const host = window.location.host || '127.0.0.1'
  return `${protocol}://${host}/ws/`
}

function appendChatMessage(item: ChatMessageItem) {
  const next = [...chatMessages.value, item]
  chatMessages.value = next.slice(-8)
}

function applyRoomSnapshot(snapshot: Record<string, any>) {
  realtimeOnlineCount.value = Number(snapshot.online_count ?? 0)
  realtimeLikeCount.value = Number(snapshot.like_count ?? 0)
}

function resetRealtimeState() {
  chatMessages.value = []
  realtimeOnlineCount.value = null
  realtimeLikeCount.value = null
  chatDraft.value = ''
  sendingChat.value = false
  sendingGiftId.value = null
  isTokenInvalid.value = false
  resetPrivilegeState()
  destroyEffectVideo()
}

function clearHeartbeat() {
  if (heartbeatTimer !== null) {
    window.clearInterval(heartbeatTimer)
    heartbeatTimer = null
  }
}

function clearReconnect() {
  if (reconnectTimer !== null) {
    window.clearTimeout(reconnectTimer)
    reconnectTimer = null
  }
}

function clearPrivilegeTimer() {
  if (privilegeTimer !== null) {
    window.clearInterval(privilegeTimer)
    privilegeTimer = null
  }
}

function startPrivilegeCountdown(expireTs: number) {
  clearPrivilegeTimer()
  privilegeActive.value = true
  privilegeExpireAt.value = expireTs
  privilegeCountdown.value = Math.max(0, Math.ceil((expireTs - Date.now()) / 1000))

  privilegeTimer = window.setInterval(() => {
    const remaining = Math.max(0, Math.ceil((privilegeExpireAt.value - Date.now()) / 1000))
    privilegeCountdown.value = remaining
    if (remaining <= 0) {
      clearPrivilegeTimer()
      privilegeActive.value = false
      privilegeCountdown.value = 0
    }
  }, 500)
}

function resetPrivilegeState() {
  clearPrivilegeTimer()
  privilegeActive.value = false
  privilegeExpireAt.value = 0
  privilegeCountdown.value = 0
  privilegeGiftName.value = ''
  privilegeToast.value = ''
}

function clearEffectVideoTimer() {
  if (effectVideo.value.timer !== null) {
    window.clearTimeout(effectVideo.value.timer)
    effectVideo.value.timer = null
  }
}

function onEffectVideoEnded() {
  effectVideo.value.show = false
  effectVideo.value.url = ''
  clearEffectVideoTimer()
}

let lastEffectPlayedAt = 0

function playGiftEffectVideo(videoUrl: string, durationMs?: number) {
  if (!videoUrl) return

  // 密集送礼时避免频繁重启 webm 解码（低端手机会卡死）：
  // 1.5s 内且是同一个特效 → 延长展示时间（不吞Gift反馈）；不同特效 → 立即切换
  const now = Date.now()
  if (now - lastEffectPlayedAt < 1500) {
    if (effectVideo.value.show && effectVideo.value.url === videoUrl && effectVideo.value.timer !== null) {
      window.clearTimeout(effectVideo.value.timer)
      effectVideo.value.timer = window.setTimeout(() => {
        onEffectVideoEnded()
      }, (durationMs || 1500) + 1000)
    }
    lastEffectPlayedAt = now
    return
  }
  lastEffectPlayedAt = now

  // 清理之前的特效视频
  clearEffectVideoTimer()
  effectVideo.value.show = false

  // 使用 nextTick 确保 DOM 更新后播放
  setTimeout(() => {
    effectVideo.value.url = videoUrl
    effectVideo.value.show = true

    // 设置超时兜底
    if (durationMs && durationMs > 0) {
      effectVideo.value.timer = window.setTimeout(() => {
        onEffectVideoEnded()
      }, durationMs + 1000)
    }
  }, 50)
}

function destroyRoomSocket() {
  socketManuallyClosed = true
  clearHeartbeat()
  clearReconnect()
  clearPrivilegeTimer()
  if (ws) {
    ws.close()
    ws = null
  }
  wsState.value = 'idle'
}

function startHeartbeat() {
  clearHeartbeat()
  heartbeatTimer = window.setInterval(() => {
    if (ws?.readyState !== WebSocket.OPEN) return
    ws.send(JSON.stringify({
      type: 'heartbeat',
      trace_id: createTraceId('heartbeat')
    }))
  }, 15000)
}

function connectRoomSocket(currentRoom: LiveRoom) {
  const roomId = Number(currentRoom.room_id || 0)
  const playToken = currentRoom.play?.play_token || ''
  const expireAt = Number(currentRoom.play?.expire_at || 0)
  if (roomId <= 0 || playToken === '' || expireAt <= 0) {
    wsState.value = 'idle'
    return
  }

  socketManuallyClosed = false
  clearHeartbeat()
  clearReconnect()
  if (ws) {
    ws.close()
    ws = null
  }

  socketRoomId = roomId
  wsState.value = 'connecting'
  const socket = new WebSocket(buildWsUrl())
  ws = socket

  socket.onopen = () => {
    const accessToken = getAccessToken()
    if (accessToken) {
      socket.send(JSON.stringify({
        type: 'auth',
        trace_id: createTraceId('auth'),
        token: accessToken,
        room_id: roomId
      }))
    } else {
      socket.send(JSON.stringify({
        type: 'auth',
        trace_id: createTraceId('auth'),
        room_id: roomId,
        play_token: playToken,
        expire_at: expireAt,
        nickname: currentNickname.value
      }))
    }
  }

  socket.onmessage = (event) => {
    let payload: any = null
    try {
      payload = JSON.parse(String(event.data || '{}'))
    } catch (parseError) {
      return
    }

    const type = String(payload.type || '')
    const data = payload.data || {}
    if (type === 'auth_ok') {
      wsState.value = 'connected'
      startHeartbeat()
      socket.send(JSON.stringify({
        type: 'join_room',
        trace_id: createTraceId('join'),
        room_id: roomId
      }))
      appendChatMessage({
        id: createTraceId('system'),
        kind: 'system',
        nickname: '',
        content: `Joined ${currentRoom.title}`
      })
      return
    }

    if (type === 'room_snapshot') {
      applyRoomSnapshot(data)
      return
    }

    if (type === 'chat_message') {
      appendChatMessage({
        id: String(data.message_id || createTraceId('chat')),
        kind: 'chat',
        nickname: String(data.user?.nickname || 'Viewer'),
        content: String(data.content || '')
      })
      sendingChat.value = false
      return
    }

    if (type === 'gift_message') {
      const giftName = String(data.gift?.name || 'Gift')
      const giftId = Number(data.gift?.gift_id || 0)
      const quantity = Math.max(1, Number(data.quantity || 1))
      const nickname = String(data.user?.nickname || 'Viewer')
      const triggerMode = String(data.gift?.trigger_mode || 'none')
      const effectVideoUrl = String(data.gift?.effect_video_url || '')
      appendChatMessage({
        id: String(data.order_no || createTraceId('gift')),
        kind: 'gift',
        nickname,
        content: `sent ${giftName} x${quantity}`
      })
      if (sendingGiftId.value === giftId && nickname === currentNickname.value) {
        sendingGiftId.value = null
      }
      if (triggerMode === 'privilege') {
        const durationSec = Number(data.gift?.trigger_duration_sec || 0)
        privilegeToast.value = `${nickname} sent ${giftName} activated VIP`
        window.setTimeout(() => { privilegeToast.value = '' }, 3000)
      }

      // 播放Gift特效视频
      if (effectVideoUrl) {
        playGiftEffectVideo(effectVideoUrl)
      }
      return
    }

    if (type === 'privilege_started') {
      const durationSec = Number(data.duration_sec || 0)
      const expireTs = Date.now() + durationSec * 1000
      const giftName = String(data.gift_name || 'VIP gift')
      privilegeGiftName.value = giftName
      startPrivilegeCountdown(expireTs)
      privilegeToast.value = `${giftName} activated VIP for ${durationSec}s`
      window.setTimeout(() => { privilegeToast.value = '' }, 4000)
      return
    }

    if (type === 'privilege_ended') {
      resetPrivilegeState()
      privilegeToast.value = 'VIP ended'
      window.setTimeout(() => { privilegeToast.value = '' }, 3000)
      return
    }

    if (type === 'stream_reload') {
      if (videoEl.value && room.value) {
        startLivePlayback()
      }
      return
    }

    if (type === 'interaction_ready') {
      const durationSec = Number(data.duration_sec || 0)
      privilegeToast.value = `AI interaction ready for ${durationSec}s`
      window.setTimeout(() => { privilegeToast.value = '' }, 4000)
      return
    }

    if (type === 'interaction_ended') {
      privilegeToast.value = 'AI interaction ended'
      window.setTimeout(() => { privilegeToast.value = '' }, 4000)
      return
    }

    if (type === 'error') {
      sendingChat.value = false
      sendingGiftId.value = null
      // token 无效时停止重连，避免反复弹窗
      if (payload.code === 'WS0401') {
        isTokenInvalid.value = true
        socketManuallyClosed = true
        if (ws) {
          ws.close()
          ws = null
        }
        wsState.value = 'idle'
        _notice('Session expired. Please sign in again.')
        return
      }
      if (payload.msg) {
        _notice(String(payload.msg))
      }
    }
  }

  socket.onerror = () => {
    wsState.value = 'error'
  }

  socket.onclose = () => {
    clearHeartbeat()
    if (ws === socket) {
      ws = null
    }
    if (socketManuallyClosed || socketRoomId !== roomId) {
      return
    }
    wsState.value = 'error'
    clearReconnect()
    reconnectTimer = window.setTimeout(() => {
      if (room.value && Number(room.value.room_id) === roomId) {
        connectRoomSocket(room.value)
      }
    }, 2000)
  }
}

function destroyLivePlayback() {
  clearPlaybackWatchdog()
  livePlaybackController?.destroy()
  livePlaybackController = null
  playbackMode.value = ''
}

function clearPlaybackWatchdog() {
  if (playbackWatchdogTimer !== null) {
    window.clearInterval(playbackWatchdogTimer)
    playbackWatchdogTimer = null
  }
}

function startPlaybackWatchdog() {
  clearPlaybackWatchdog()
  lastPausedTime = 0
  playbackWatchdogTimer = window.setInterval(() => {
    const v = videoEl.value
    if (!v || !livePlaybackController) {
      clearPlaybackWatchdog()
      return
    }

    // 检测 poster 状态：视频无媒体源
    if (v.networkState === 3) {
      console.warn('Playback watchdog: no media source, restarting')
      const currentRoomId = routeRoomId.value
      if (currentRoomId > 0) {
        loadRoom(currentRoomId)
      }
      return
    }

    // 跟踪暂停时长，超过 10s才干预（短暂暂停是正常缓冲）
    if (v.paused && !v.ended) {
      if (lastPausedTime === 0) {
        lastPausedTime = Date.now()
        return
      }
      const elapsed = Date.now() - lastPausedTime
      if (elapsed >= 10000) {
        console.warn('Playback watchdog: paused 10s+, resuming')
        v.play().catch(() => {})
        lastPausedTime = 0
      }
    } else {
      lastPausedTime = 0
    }
  }, 8000)
}

function destroyEffectVideo() {
  clearEffectVideoTimer()
  effectVideo.value.show = false
  effectVideo.value.url = ''
}

async function startLivePlayback() {
  if (!videoEl.value || !room.value) return

  destroyLivePlayback()
  livePlaybackController = createLivePlaybackController({
    videoEl: videoEl.value,
    webrtcUrl: room.value.play?.webrtc_url,
    hlsUrl: room.value.play?.hls_url,
    previewUrl: room.value.preview_video_url,
    muted: isMuted.value,
    onModeChange: (mode) => {
      playbackMode.value = mode
    }
  })

  try {
    await livePlaybackController.play()
    startPlaybackWatchdog()
  } catch (playError) {
    console.warn('live room play failed', playError)
  }
}

async function loadRoom(roomId: number) {
  destroyLivePlayback()
  destroyRoomSocket()
  resetRealtimeState()
  error.value = ''
  room.value = null

  if (roomId <= 0) {
    error.value = 'Room not found'
    return
  }

  loading.value = true
  const res = await liveRoomDetail(roomId)
  loading.value = false

  if (!res.success) {
    error.value = 'Unable to load room'
    return
  }

  room.value = res.data
  baseStore.routeData = res.data

  appendChatMessage({
    id: createTraceId('welcome'),
    kind: 'system',
    nickname: '',
    content: res.data.subtitle || `Welcome to ${res.data.title}`
  })
  await startLivePlayback()
  connectRoomSocket(res.data)
}

function sendChat() {
  const currentRoomId = routeRoomId.value
  const content = chatDraft.value.trim()
  if (!canSendChat.value || !ws || ws.readyState !== WebSocket.OPEN || currentRoomId <= 0) {
    if (room.value?.interaction?.allow_chat) {
      _notice('Chat is disconnected')
    }
    return
  }
  if (content === '') {
    _notice('Enter a message')
    return
  }

  sendingChat.value = true
  ws.send(JSON.stringify({
    type: 'send_chat',
    trace_id: createTraceId('chat'),
    room_id: currentRoomId,
    content
  }))
  chatDraft.value = ''
}

function sendGift(gift: LiveGiftInfo) {
  const currentRoomId = routeRoomId.value
  if (!canSendGift.value || !ws || ws.readyState !== WebSocket.OPEN || currentRoomId <= 0) {
    if (room.value?.interaction?.allow_gift) {
      _notice('Gifts unavailable')
    }
    return
  }

  sendingGiftId.value = gift.gift_id
  ws.send(JSON.stringify({
    type: 'send_gift',
    trace_id: createTraceId('gift'),
    room_id: currentRoomId,
    gift_id: gift.gift_id,
    quantity: 1
  }))
}

function goBack() {
  clearPrivilegeTimer()
  // 仅当 SPA 路由栈里确有上一页时才 back；站外直链进入（history 无 back 状态）直接回 /home
  const backRoute = (router.options.history.state as { back?: string } | null)?.back
  if (backRoute) {
    router.back()
    return
  }
  router.push('/home')
}

watch(
  routeRoomId,
  (roomId) => {
    if (isLoggedIn()) loadRoom(roomId)
  },
  { immediate: true }
)

watch(isMuted, (muted) => {
  if (videoEl.value) {
    videoEl.value.muted = muted
  }
})

onMounted(() => {
  // 未登录 → 跳转 AI 前端登录
  if (!isLoggedIn()) {
    var aiLoginUrl = '/ai/Login.html'
    var backUrl = window.location.href
    window.location.href = aiLoginUrl + '?redirect=' + encodeURIComponent(backUrl)
    return
  }
  if (videoEl.value) {
    videoEl.value.muted = isMuted.value
  }
})

onUnmounted(() => {
  destroyLivePlayback()
  destroyRoomSocket()
  destroyEffectVideo()
})
</script>

<style scoped lang="less">
.live-room-page {
  position: relative;
  width: 100%;
  height: calc(var(--vh, 1vh) * 100);
  overflow: hidden;
  background: #000;
  color: white;

  .player {
    max-width: 100%;
    height: 100%;
    display: block;
    margin: 0 auto;
    background: #000;
  }

  .effect-video {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    object-fit: contain;
    z-index: 5;
    pointer-events: none;
    background: transparent;
    animation: effectFadeIn 0.3s ease-out;
  }

  @keyframes effectFadeIn {
    from { opacity: 0; transform: scale(0.96); }
    to { opacity: 1; transform: scale(1); }
  }

  .overlay {
    position: absolute;
    inset: 0;
    z-index: 10;
    pointer-events: none;
  }

  .overlay > * {
    pointer-events: auto;
  }

  .top-bar {
    position: absolute;
    top: 14rem;
    left: 12rem;
    right: 12rem;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10rem;
  }

  .badges {
    display: flex;
    flex-wrap: wrap;
    gap: 8rem;
  }

  .pill {
    padding: 6rem 10rem;
    border-radius: 999rem;
    font-size: 11rem;
    line-height: 1;
    border: 1px solid transparent;

    &.hot {
      background: linear-gradient(135deg, rgba(255, 73, 120, 0.95), rgba(255, 154, 68, 0.95));
    }

    &.subtle {
      background: rgba(10, 10, 10, 0.4);
      border-color: rgba(255, 255, 255, 0.14);
    }

    &.privilege {
      background: linear-gradient(135deg, rgba(199, 68, 255, 0.92), rgba(255, 106, 184, 0.88));
      color: white;
      font-weight: 600;
      animation: privilegePulse 1.2s ease-in-out infinite;
    }
  }

  @keyframes privilegePulse {
    0%,
    100% {
      opacity: 1;
    }
    50% {
      opacity: 0.72;
    }
  }

  .privilege-toast {
    position: absolute;
    top: 52rem;
    left: 50%;
    transform: translateX(-50%);
    padding: 8rem 18rem;
    border-radius: 999rem;
    font-size: 11rem;
    font-weight: 500;
    color: #ffeabd;
    background: linear-gradient(135deg, rgba(199, 68, 255, 0.42), rgba(255, 106, 184, 0.36));
    border: 1px solid rgba(199, 68, 255, 0.46);
    backdrop-filter: blur(10rem);
    white-space: nowrap;
    z-index: 2;
    animation: toastSlideIn 0.28s ease-out;
  }

  @keyframes toastSlideIn {
    from {
      opacity: 0;
      transform: translateX(-50%) translateY(-8rem);
    }
    to {
      opacity: 1;
      transform: translateX(-50%) translateY(0);
    }
  }

  .close-btn {
    border: 0;
    color: white;
    font-size: 12rem;
    border-radius: 999rem;
    padding: 8rem 14rem;
    background: rgba(10, 10, 10, 0.5);
    backdrop-filter: blur(12rem);
  }

  .center-tip {
    position: absolute;
    left: 50%;
    top: 50%;
    transform: translate(-50%, -50%);
    min-width: 160rem;
    text-align: center;
    padding: 12rem 18rem;
    border-radius: 16rem;
    font-size: 14rem;
    background: rgba(10, 10, 10, 0.55);

    &.error {
      color: #ffd3d3;
    }
  }

  .right-panel {
    position: absolute;
    right: 12rem;
    bottom: 176rem;
    display: flex;
    flex-direction: column;
    gap: 10rem;
  }

  .metric {
    min-width: 64rem;
    padding: 8rem 10rem;
    border-radius: 14rem;
    text-align: center;
    background: rgba(10, 10, 10, 0.38);
    backdrop-filter: blur(14rem);
    border: 1px solid rgba(255, 255, 255, 0.1);

    span,
    strong {
      display: block;
    }

    span {
      font-size: 10rem;
      opacity: 0.78;
    }

    strong {
      margin-top: 3rem;
      font-size: 13rem;
      font-weight: 600;
    }
  }

  .playback-banner {
    position: absolute;
    left: 12rem;
    top: 56rem;
    display: inline-flex;
    align-items: center;
    gap: 8rem;
    max-width: calc(100% - 110rem);
    padding: 8rem 12rem;
    border-radius: 999rem;
    font-size: 11rem;
    line-height: 1;
    border: 1px solid rgba(255, 255, 255, 0.14);
    backdrop-filter: blur(14rem);
    background: rgba(10, 10, 10, 0.42);

    &.is-webrtc {
      .mode-chip {
        background: rgba(79, 209, 140, 0.22);
        color: #8df0b7;
      }
    }

    &.is-preview {
      .mode-chip {
        background: rgba(255, 176, 32, 0.22);
        color: #ffd47b;
      }
    }

    &.is-pending {
      .mode-chip {
        background: rgba(255, 255, 255, 0.16);
        color: rgba(255, 255, 255, 0.86);
      }
    }
  }

  .mode-chip {
    flex: 0 0 auto;
    padding: 6rem 10rem;
    border-radius: 999rem;
    font-weight: 600;
  }

  .mode-copy {
    min-width: 0;
    color: rgba(255, 255, 255, 0.78);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  .bottom-panel {
    position: absolute;
    left: 0;
    right: 0;
    bottom: 0;
    padding: 16rem 12rem 18rem;
  }

  .comments {
    display: flex;
    flex-direction: column;
    gap: 6rem;
    max-width: calc(100% - 84rem);
    margin-bottom: 14rem;
  }

  .comment {
    width: fit-content;
    max-width: 100%;
    padding: 6rem 10rem;
    line-height: 1.45;
    border-radius: 12rem;
    font-size: 12rem;
    background: rgba(10, 10, 10, 0.38);
    border: 1px solid rgba(255, 255, 255, 0.08);
    backdrop-filter: blur(12rem);

    &.notice {
      color: #c8e6ff;
    }

    &.gift {
      color: #ffd47b;
    }
  }

  .ws-status {
    &.is-connected {
      color: #8df0b7;
    }

    &.is-connecting {
      color: #98c8ff;
    }

    &.is-error {
      color: #ffd47b;
    }
  }

  .comment-author {
    margin-right: 4rem;
    color: rgba(255, 255, 255, 0.78);
  }

  .gift-row {
    display: flex;
    gap: 8rem;
    overflow-x: auto;
    padding-bottom: 8rem;
    margin: 0 84rem 10rem 0;
    -ms-overflow-style: none;
    scrollbar-width: none;

    &::-webkit-scrollbar {
      display: none;
    }
  }

  .gift-chip {
    flex: 0 0 auto;
    display: inline-flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 4rem;
    min-width: 74rem;
    padding: 8rem 10rem;
    border: 1px solid rgba(255, 255, 255, 0.1);
    border-radius: 14rem;
    color: white;
    background: rgba(18, 18, 24, 0.6);
    backdrop-filter: blur(12rem);

    &.active {
      border-color: rgba(255, 154, 68, 0.7);
      background: rgba(255, 154, 68, 0.24);
    }

    &:disabled {
      opacity: 0.56;
    }
  }

  .gift-name {
    font-size: 12rem;
    font-weight: 600;
  }

  .gift-price {
    font-size: 10rem;
    color: rgba(255, 255, 255, 0.7);
  }

  .room-meta {
    padding: 10rem 12rem;
    border-radius: 14rem;
    background: linear-gradient(180deg, rgba(14, 14, 18, 0.72), rgba(8, 8, 12, 0.86));
    border: 1px solid rgba(255, 255, 255, 0.08);
    backdrop-filter: blur(18rem);
  }

  .meta-row {
    display: flex;
    align-items: center;
    gap: 10rem;
  }

  .avatar {
    width: 40rem;
    height: 40rem;
    border-radius: 50%;
    object-fit: cover;
    background: rgba(255, 255, 255, 0.12);
  }

  .host-text {
    flex: 1;
    min-width: 0;
  }

  .host-name {
    flex: 0 0 auto;
    font-size: 12rem;
    color: rgba(255, 255, 255, 0.75);
    font-size: 12rem;
    white-space: nowrap;
  }

  .chat-input {
    flex: 1;
    min-width: 0;
    padding: 9rem 14rem;
    border: 0;
    outline: none;
    border-radius: 999rem;
    font-size: 12rem;
    -webkit-appearance: none;
    color: rgba(255, 255, 255, 0.8);
    background: rgba(255, 255, 255, 0.1);
    caret-color: white;

    &.disabled {
      opacity: 0.55;
    }

    &::placeholder {
      color: rgba(255, 255, 255, 0.48);
    }
  }

  .send-btn {
    flex: 0 0 auto;
    min-width: 48rem;
    padding: 8rem 12rem;
    border-radius: 999rem;
    border: 0;
    color: white;
    font-size: 12rem;
    background: linear-gradient(135deg, #ff4978, #ff9a44);

    &:disabled {
      opacity: 0.5;
    }
  }
}
</style>

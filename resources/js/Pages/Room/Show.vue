<script setup lang="ts">
import { ref, computed, onMounted, onUnmounted, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import BrandLogo from '../../Components/BrandLogo.vue';
import LoadingScreen from '../../Components/LoadingScreen.vue';
import AppIcon, { type IconName } from '../../Components/AppIcon.vue';
import { useWebRTC } from '../../Composables/useWebRTC';
import { useSoundEffects } from '../../Composables/useSoundEffects';
import DoodleBoard from '../../Components/Activities/DoodleBoard.vue';
import TriviaDuel from '../../Components/Activities/TriviaDuel.vue';

interface Props {
  room: {
    id: string;
    vibe: string;
    type: string;
    started_at: string;
  };
  currentUserId?: string;
  partnerName?: string;
  starterPrompt?: string;
  sharedInterests?: string[];
  inviteUrl?: string | null;
  isInitiator?: boolean;
  iceServers?: any[];
}

const props = withDefaults(defineProps<Props>(), {
  currentUserId: 'guest_user',
  partnerName: 'Stranger',
  starterPrompt: 'What song instantly puts you in a good mood?',
  sharedInterests: () => [],
  inviteUrl: null,
  isInitiator: false,
  iceServers: () => [],
});

const copiedInvite = ref(false);
async function copyInviteLink() {
  if (!props.inviteUrl) return;
  try {
    await navigator.clipboard.writeText(props.inviteUrl);
    copiedInvite.value = true;
    setTimeout(() => {
      copiedInvite.value = false;
    }, 2200);
  } catch {
    // Fallback ignored if clipboard blocked
  }
}

const myUserId = props.currentUserId;
const { isMuted, toggleMute, playMatch, playMessage, playReaction, playKeep } = useSoundEffects();

const reactionOptions: Array<{ key: IconName; label: string; colorClass: string }> = [
  { key: 'flame', label: 'Fire', colorClass: 'text-[#FF8A7A]' },
  { key: 'smile', label: 'Smile', colorClass: 'text-[#FFD36E]' },
  { key: 'heart', label: 'Heart', colorClass: 'text-[#FF5C7A]' },
  { key: 'sparkles', label: 'Sparkle', colorClass: 'text-[#8B7CFF]' },
  { key: 'star', label: 'Star', colorClass: 'text-[#5EEAD4]' },
  { key: 'thumbs-up', label: 'Nice', colorClass: 'text-[#7FB3FF]' },
];

const postCallMoods: Array<{ icon: IconName; label: string }> = [
  { icon: 'frown', label: 'Heavy' },
  { icon: 'meh', label: 'Neutral' },
  { icon: 'smile', label: 'Better' },
  { icon: 'sun', label: 'Light' },
  { icon: 'sparkles', label: 'Uplifted' },
];

function resolveReactionIcon(raw: string): IconName {
  const valid: IconName[] = ['flame', 'smile', 'heart', 'sparkles', 'star', 'thumbs-up'];
  return valid.includes(raw as IconName) ? (raw as IconName) : 'sparkles';
}

function getReactionColor(icon: IconName): string {
  return reactionOptions.find((r) => r.key === icon)?.colorClass ?? 'text-[#8B7CFF]';
}

// Floating live reactions, typing indicator, and Omegle Esc-Esc state
interface FloatingReaction {
  id: number;
  icon: IconName;
  left: number;
}
const floatingReactions = ref<FloatingReaction[]>([]);
const partnerIsTyping = ref(false);
const currentStarterPrompt = ref(props.starterPrompt);
const escArmed = ref(false);
let escArmTimer: ReturnType<typeof setTimeout> | null = null;
let typingStopTimer: ReturnType<typeof setTimeout> | null = null;
let partnerTypingTimeout: ReturnType<typeof setTimeout> | null = null;
let lastTypingSentAt = 0;

function spawnFloatingReaction(raw: string) {
  const id = Date.now() + Math.random();
  const left = 15 + Math.floor(Math.random() * 70);
  floatingReactions.value.push({ id, icon: resolveReactionIcon(raw), left });
  playReaction();
  setTimeout(() => {
    floatingReactions.value = floatingReactions.value.filter((r) => r.id !== id);
  }, 1900);
}

// Timer
const seconds = ref(0);
let timerInterval: any = null;

// WebRTC Composable
const {
  localStream,
  remoteStream,
  isCamActive,
  isMicActive,
  isMaskMode,
  isConnected,
  isConnecting,
  connectionFailed,
  unmaskRequestedByMe,
  unmaskRequestedByPeer,
  startMedia,
  initPeerConnection,
  handleSignal,
  requestUnmask,
  acceptUnmask,
  retryConnection,
  toggleCam,
  toggleMic,
  toggleMask,
  closePeerConnection,
} = useWebRTC();

const localVideoRef = ref<HTMLVideoElement | null>(null);
const remoteVideoRef = ref<HTMLVideoElement | null>(null);
const endReason = ref<string | null>(null);
const roomEndedByServer = ref(false);
const isFindingNext = ref(false);
const nextSecondsWaiting = ref(0);
let nextPollInterval: any = null;
let nextTimerInterval: any = null;
let nextAbortController: AbortController | null = null;
let roomLeftCleanly = false;

const hasRemoteVideo = computed(() => {
  return !!(remoteStream.value && remoteStream.value.getVideoTracks().length > 0);
});

// Show peer video immediately like Omegle (user can still blur/mute/report anytime)
const strangerUnblurred = ref(true);
const strangerKeepType = ref<string | null>(null);
let roomChannel: any = null;

async function sendSignal(signalType: string, payload: any) {
  try {
    await fetch(`/room/${props.room.id}/signal`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
      },
      body: JSON.stringify({
        signalType,
        payload,
        sender_id: myUserId,
      }),
    });
  } catch (e) {
    console.warn('Signal send error:', e);
  }
}

function setupEcho() {
  const echoInstance = typeof window !== 'undefined' ? (window as any).Echo : null;
  if (!echoInstance) {
    console.warn('Echo not ready yet. Retrying in 400ms...');
    setTimeout(setupEcho, 400);
    return;
  }

  roomChannel = echoInstance.private(`room.${props.room.id}`);

  const handleIncomingMessage = (data: any) => {
    if (data.senderId !== myUserId && data.senderId !== props.currentUserId) {
      partnerIsTyping.value = false;
      playMessage();
      messages.value.push({
        sender: 'stranger',
        text: data.body,
        time: 'Now',
      });
    }
  };

  roomChannel.listen('.message.sent', handleIncomingMessage);
  roomChannel.listen('message.sent', handleIncomingMessage);
  roomChannel.listen('MessageSent', handleIncomingMessage);

  const handleIncomingSignal = (data: any) => {
    if (data.senderId !== myUserId && data.senderId !== props.currentUserId) {
      handleSignal(data.signalType, data.payload, async (answer) => {
        await sendSignal('answer', answer);
      });
    }
  };

  roomChannel.listen('.webrtc.signal', handleIncomingSignal);
  roomChannel.listen('webrtc.signal', handleIncomingSignal);
  roomChannel.listen('WebRtcSignal', handleIncomingSignal);

  const handleRoomEnded = (data?: { reason?: string }) => {
    if (roomLeftCleanly || isFindingNext.value) return;
    roomEndedByServer.value = true;
    endReason.value = data?.reason ?? 'skip';
    showPostCall.value = true;
  };
  roomChannel.listen('.room.ended', handleRoomEnded);
  roomChannel.listen('room.ended', handleRoomEnded);
  roomChannel.listen('RoomEnded', handleRoomEnded);

  roomChannel.listen('.keep.requested', (data: any) => {
    if (data.senderId !== myUserId && data.senderId !== props.currentUserId) {
      strangerKeepType.value = data.keepType;
      playKeep();
    }
  });

  roomChannel.listen('.room.reaction', (data: { senderId: string; emoji: string }) => {
    if (data.senderId !== myUserId && data.senderId !== props.currentUserId) {
      spawnFloatingReaction(data.emoji);
    }
  });

  roomChannel.listen('.user.typing', (data: { senderId: string; typing: boolean }) => {
    if (data.senderId !== myUserId && data.senderId !== props.currentUserId) {
      partnerIsTyping.value = !!data.typing;
      if (partnerTypingTimeout) clearTimeout(partnerTypingTimeout);
      if (data.typing) {
        partnerTypingTimeout = setTimeout(() => {
          partnerIsTyping.value = false;
        }, 4000);
      }
    }
  });
}

function handleKeyDown(e: KeyboardEvent) {
  if (e.key !== 'Escape' || showPostCall.value || isFindingNext.value) return;
  if (activeActivity.value !== 'none') {
    activeActivity.value = 'none';
    return;
  }
  if (escArmed.value) {
    escArmed.value = false;
    if (escArmTimer) clearTimeout(escArmTimer);
    handleNextMatch();
  } else {
    escArmed.value = true;
    if (escArmTimer) clearTimeout(escArmTimer);
    escArmTimer = setTimeout(() => {
      escArmed.value = false;
    }, 2200);
  }
}

function handlePageHide() {
  if (roomLeftCleanly || roomEndedByServer.value || typeof navigator === 'undefined') return;
  roomLeftCleanly = true;
  if (typeof navigator.sendBeacon === 'function') {
    navigator.sendBeacon(`/room/${props.room.id}/leave`);
  }
}

onMounted(async () => {
  playMatch();
  timerInterval = setInterval(() => {
    seconds.value++;
  }, 1000);

  if (typeof window !== 'undefined') {
    window.addEventListener('pagehide', handlePageHide);
    window.addEventListener('keydown', handleKeyDown);
  }

  // Connect to Reverb Echo channel
  setupEcho();

  // If room is video or mask mode, request media
  if (props.room.type !== 'text') {
    const isMask = props.room.type === 'mask';
    const stream = await startMedia(true, true, isMask);
    if (stream && localVideoRef.value && stream.getVideoTracks().length > 0) {
      localVideoRef.value.srcObject = stream;
    }

    // Initialize peer connection with deterministic initiator
    initPeerConnection(props.room.id, props.iceServers, props.isInitiator, async (signalType, payload) => {
      await sendSignal(signalType, payload);
    });
  }
});

watch(localStream, (newStream) => {
  if (newStream && localVideoRef.value && newStream.getVideoTracks().length > 0) {
    localVideoRef.value.srcObject = newStream;
    localVideoRef.value.play().catch(() => {});
  }
});

watch(remoteStream, (newStream) => {
  if (newStream && remoteVideoRef.value) {
    remoteVideoRef.value.srcObject = newStream;
    remoteVideoRef.value.play().catch(() => {});
  }
}, { immediate: true });

function cancelNextSearch() {
  if (nextAbortController) {
    nextAbortController.abort();
    nextAbortController = null;
  }
  if (nextPollInterval) clearInterval(nextPollInterval);
  if (nextTimerInterval) clearInterval(nextTimerInterval);
  nextPollInterval = null;
  nextTimerInterval = null;
  isFindingNext.value = false;
  nextSecondsWaiting.value = 0;
}

onUnmounted(() => {
  handlePageHide();
  if (timerInterval) clearInterval(timerInterval);
  if (escArmTimer) clearTimeout(escArmTimer);
  if (typingStopTimer) clearTimeout(typingStopTimer);
  if (partnerTypingTimeout) clearTimeout(partnerTypingTimeout);
  cancelNextSearch();
  if (typeof window !== 'undefined') {
    window.removeEventListener('pagehide', handlePageHide);
    window.removeEventListener('keydown', handleKeyDown);
  }
  if (roomChannel && typeof window !== 'undefined' && (window as any).Echo) {
    (window as any).Echo.leave(`room.${props.room.id}`);
  }
  closePeerConnection();
});

function formatTimer(s: number) {
  const mins = Math.floor(s / 60);
  const secs = s % 60;
  return `${mins.toString().padStart(2, '0')}:${secs.toString().padStart(2, '0')}`;
}

// Chat state - authentic live messaging between peers
const messages = ref<{ sender: 'you' | 'stranger' | 'system'; text: string; time: string }[]>([
  {
    sender: 'system',
    text: `Connected with a stranger in ${props.room.vibe} vibe. Say hello!`,
    time: 'Now',
  },
]);
const inputMessage = ref('');

async function sendMessage() {
  if (!inputMessage.value.trim()) return;
  const text = inputMessage.value.trim();
  messages.value.push({
    sender: 'you',
    text,
    time: 'Now',
  });
  inputMessage.value = '';

  try {
    await fetch(`/room/${props.room.id}/message`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
      },
      body: JSON.stringify({
        body: text,
        sender_id: myUserId,
      }),
    });
  } catch (e) {
    console.error(e);
  }
}

// Activities drawer
const showActivities = ref(false);
const activeActivity = ref<'none' | 'doodle' | 'trivia' | 'breathing' | 'icebreaker'>('none');
const breathPhase = ref<'Inhale' | 'Hold' | 'Exhale'>('Inhale');
let breathInterval: any = null;

function toggleBreathing() {
  if (activeActivity.value === 'breathing') {
    activeActivity.value = 'none';
    if (breathInterval) clearInterval(breathInterval);
  } else {
    activeActivity.value = 'breathing';
    showActivities.value = false;
    let step = 0;
    breathInterval = setInterval(() => {
      step = (step + 1) % 3;
      if (step === 0) breathPhase.value = 'Inhale';
      else if (step === 1) breathPhase.value = 'Hold';
      else breathPhase.value = 'Exhale';
    }, 4000);
  }
}

// Icebreaker
const icebreakerQuestion = ref('What is something small that made you smile today?');
const icebreakers = [
  'What is something small that made you smile today?',
  'If you could teleport anywhere right now for 10 minutes, where?',
  'What song always calms you down when stressed?',
  'What is your go-to late night comfort food?',
];
function nextIcebreaker() {
  activeActivity.value = 'icebreaker';
  showActivities.value = false;
  const next = icebreakers[Math.floor(Math.random() * icebreakers.length)];
  icebreakerQuestion.value = next;
}

// Floating reactions (live broadcast to both peers)
const reactions = ref<{ id: number; emoji: string; x: number }[]>([]);
function sendReaction(emoji: string) {
  spawnFloatingReaction(emoji);
  fetch(`/room/${props.room.id}/react`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'Accept': 'application/json',
      'X-CSRF-TOKEN': (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content || '',
    },
    body: JSON.stringify({ emoji }),
  }).catch(() => {});
}

function rerollStarterPrompt() {
  const candidates = icebreakers.filter((p) => p !== currentStarterPrompt.value);
  currentStarterPrompt.value = candidates[Math.floor(Math.random() * candidates.length)] || icebreakers[0];
}

function sendTypingState(typing: boolean) {
  fetch(`/room/${props.room.id}/typing`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'Accept': 'application/json',
      'X-CSRF-TOKEN': (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content || '',
    },
    body: JSON.stringify({ typing }),
  }).catch(() => {});
}

function handleTypingInput() {
  const now = Date.now();
  if (now - lastTypingSentAt > 1500) {
    lastTypingSentAt = now;
    sendTypingState(true);
  }
  if (typingStopTimer) clearTimeout(typingStopTimer);
  typingStopTimer = setTimeout(() => {
    sendTypingState(false);
  }, 2200);
}

// End / Skip flow & Post-Call Screen
const showPostCall = ref(false);
const selectedMood = ref<number | null>(null);
const selectedKeep = ref<'friend' | 'rival' | 'spark' | 'confidant' | null>(null);
const keepSent = ref(false);

async function handleSkip() {
  try {
    await fetch(`/room/${props.room.id}/skip`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-TOKEN': (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content || '',
      },
    });
  } catch (e) {
    console.error(e);
  }
  showPostCall.value = true;
}

function handlePanicSkip() {
  closePeerConnection();
  router.visit('/');
}

async function sendKeep(type: 'friend' | 'rival' | 'spark' | 'confidant') {
  selectedKeep.value = type;
  keepSent.value = true;
  try {
    await fetch(`/room/${props.room.id}/keep`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-TOKEN': (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content || '',
      },
      body: JSON.stringify({ type }),
    });
  } catch (e) {
    console.error(e);
  }
}

async function handleReport() {
  try {
    await fetch(`/room/${props.room.id}/report`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-TOKEN': (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content || '',
      },
      body: JSON.stringify({ category: 'Inappropriate Content' }),
    });
  } catch (e) {
    console.error(e);
  }
  closePeerConnection();
  router.visit('/');
}

async function handleNextMatch() {
  cancelNextSearch();
  roomLeftCleanly = true;
  showPostCall.value = false;
  if (roomChannel && typeof window !== 'undefined' && (window as any).Echo) {
    (window as any).Echo.leave(`room.${props.room.id}`);
    roomChannel = null;
  }
  closePeerConnection();
  isFindingNext.value = true;
  nextSecondsWaiting.value = 0;

  const controller = new AbortController();
  nextAbortController = controller;

  nextTimerInterval = setInterval(() => {
    nextSecondsWaiting.value++;
  }, 1000);

  try {
    const res = await fetch(`/room/${props.room.id}/next`, {
      method: 'POST',
      signal: controller.signal,
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content || '',
      },
    });

    if (controller.signal.aborted) return;

    if (!res.ok) {
      cancelNextSearch();
      router.visit('/');
      return;
    }

    const data = await res.json();
    if (controller.signal.aborted) return;

    if (data.status === 'matched' && data.room_id) {
      cancelNextSearch();
      router.visit(`/room/${data.room_id}`);
      return;
    }

    if (data.status === 'waiting' && data.ticket_id) {
      const ticketId = data.ticket_id;
      nextPollInterval = setInterval(async () => {
        if (controller.signal.aborted) return;
        try {
          const relaxParam = nextSecondsWaiting.value >= 8 ? '&relax=1' : '';
          const pollRes = await fetch(`/match/status?ticket_id=${ticketId}${relaxParam}`, {
            signal: controller.signal,
            headers: { 'Accept': 'application/json' },
          });
          if (controller.signal.aborted) return;
          if (pollRes.ok) {
            const pollData = await pollRes.json();
            if (pollData.status === 'matched' && pollData.room_id && !controller.signal.aborted) {
              cancelNextSearch();
              router.visit(`/room/${pollData.room_id}`);
            }
          }
        } catch (err: any) {
          if (err?.name !== 'AbortError') {
            console.error('Next match polling error:', err);
          }
        }
      }, 1000);
      return;
    }
  } catch (e: any) {
    if (e?.name === 'AbortError') return;
    console.error('Failed 1-tap next:', e);
  }

  cancelNextSearch();
  router.visit('/');
}
</script>

<template>
  <div class="h-screen w-screen bg-bg text-text-base flex flex-col justify-between overflow-hidden relative">
    <!-- 1-Tap Next Stranger Loading Overlay -->
    <LoadingScreen
      v-if="isFindingNext"
      :status-text="nextSecondsWaiting >= 8 ? `Expanding search to any ${room.type} vibe...` : `Finding your next ${room.vibe} stranger...`"
      :seconds-waiting="nextSecondsWaiting"
      :show-companion-option="false"
      @cancel="() => { cancelNextSearch(); router.visit('/'); }"
    />

    <!-- Top Action Bar -->
    <header class="h-14 px-4 border-b border-border bg-surface/80 backdrop-blur-md flex items-center justify-between z-20 shrink-0">
      <div class="flex items-center gap-3">
        <!-- Clean Brand Logo Mark -->
        <BrandLogo size="xs" :animated="false" />
        <span class="px-2.5 py-0.5 rounded-pill text-xs font-semibold bg-surface-2 border border-border text-primary">
          Vibe: {{ room.vibe }}
        </span>
        <span class="px-2 py-0.5 rounded-pill text-[11px] font-medium bg-surface-2 border border-border text-text-muted">
          {{ room.type.toUpperCase() }}
        </span>
        <span class="font-mono text-xs text-text-muted">{{ formatTimer(seconds) }}</span>
      </div>

      <div class="flex items-center gap-2">
        <button
          type="button"
          @click="toggleMute"
          :title="isMuted ? 'Unmute chimes' : 'Mute chimes'"
          class="px-2.5 py-1.5 text-xs rounded-pill bg-surface-2 border border-border text-text-muted hover:text-white transition inline-flex items-center justify-center"
        >
          <AppIcon :name="isMuted ? 'volume-off' : 'volume'" class="w-4 h-4" />
        </button>
        <button
          @click="handlePanicSkip"
          title="Panic Skip (Immediate Exit)"
          class="px-2.5 py-1 text-xs font-medium rounded-pill text-danger bg-danger/10 hover:bg-danger/20 transition inline-flex items-center gap-1"
        >
          <AppIcon name="alert" class="w-3.5 h-3.5" />
          <span>Panic</span>
        </button>
        <button
          @click="handleNextMatch"
          title="Press Esc twice for instant Next Stranger"
          :class="[
            'px-4 py-1.5 text-xs font-semibold rounded-pill text-white spring-interactive brand-glow inline-flex items-center gap-1',
            escArmed ? 'bg-coral animate-pulse' : 'bg-primary hover:opacity-90'
          ]"
        >
          <span>{{ escArmed ? 'Press Esc again' : 'Next' }}</span>
          <AppIcon name="arrow-right" class="w-3.5 h-3.5" />
        </button>
      </div>
    </header>

    <!-- Weak Network Video Recovery Banner -->
    <div
      v-if="connectionFailed && room.type !== 'text'"
      role="alert"
      class="px-4 py-2 bg-danger/15 border-b border-danger/30 text-xs flex items-center justify-between gap-3 z-20"
    >
      <span class="text-white">Weak network — video connection dropped. You can keep chatting in text or retry video.</span>
      <button
        type="button"
        @click="retryConnection"
        class="px-3 py-1 rounded-pill bg-white/15 hover:bg-white/25 text-white font-semibold shrink-0 transition"
      >
        Retry Video
      </button>
    </div>

    <!-- Mutual Unmask Banner (Mask Mode) -->
    <div
      v-if="room.type === 'mask' && isMaskMode && isConnected"
      class="px-4 py-2 bg-primary/15 border-b border-primary/30 text-xs flex items-center justify-between gap-3 z-20"
    >
      <span v-if="unmaskRequestedByPeer" class="text-white font-medium inline-flex items-center gap-1.5">
        <AppIcon name="mask" class="w-4 h-4 text-[#FF8A7A] shrink-0" />
        <span>{{ partnerName }} wants to unmask together!</span>
      </span>
      <span v-else-if="unmaskRequestedByMe" class="text-[#D6D2FF]">
        Waiting for {{ partnerName }} to accept mutual unmask...
      </span>
      <span v-else class="text-[#D6D2FF] inline-flex items-center gap-1.5">
        <AppIcon name="mask" class="w-4 h-4 text-[#8B7CFF] shrink-0" />
        <span>Pixel Mask active — both sides stay masked until you mutually reveal.</span>
      </span>

      <button
        v-if="unmaskRequestedByPeer"
        type="button"
        @click="acceptUnmask"
        class="px-3.5 py-1 rounded-pill bg-mint text-[#0F1020] font-bold shrink-0 hover:opacity-90 transition"
      >
        Reveal Together
      </button>
      <button
        v-else-if="!unmaskRequestedByMe"
        type="button"
        @click="requestUnmask"
        class="px-3.5 py-1 rounded-pill bg-primary text-white font-semibold shrink-0 hover:opacity-90 transition"
      >
        Request Unmask
      </button>
    </div>

    <!-- Main Live Body -->
    <main class="flex-1 flex flex-col md:flex-row overflow-hidden relative">
      
      <!-- Video / WebRTC Presence Stage -->
      <section class="flex-1 bg-surface-2 relative flex items-center justify-center overflow-hidden min-h-[220px]">
        <!-- Full-Bleed Omegle-Style Video Stage -->
        <div class="w-full h-full flex flex-col items-center justify-center relative p-2 sm:p-4">
          <!-- Stranger Video Tile (Full-bleed cinematic stage) -->
          <div
            class="w-full h-full rounded-card border border-border/80 flex flex-col items-center justify-center relative bg-surface overflow-hidden transition-all shadow-2xl"
          >
            <!-- Floating Live Icon Reactions Layer -->
            <div class="pointer-events-none absolute inset-0 overflow-hidden z-20">
              <span
                v-for="r in floatingReactions"
                :key="r.id"
                :class="[
                  'absolute bottom-8 w-11 h-11 rounded-full bg-[#0F1020]/80 border border-white/15 backdrop-blur-md flex items-center justify-center animate-reaction-float drop-shadow-lg',
                  getReactionColor(r.icon)
                ]"
                :style="{ left: `${r.left}%` }"
              >
                <AppIcon :name="r.icon" class="w-6 h-6" />
              </span>
            </div>

            <!-- WebRTC Remote Video Feed -->
            <video
              v-show="remoteStream && hasRemoteVideo"
              ref="remoteVideoRef"
              autoplay
              playsinline
              :class="[
                'w-full h-full object-cover rounded-card transition-all duration-500',
                !strangerUnblurred && room.type !== 'text' ? 'blur-2xl scale-105' : 'blur-0'
              ]"
            ></video>

            <!-- Live Partner Name Badge (Bottom Left) -->
            <div
              v-if="remoteStream && hasRemoteVideo"
              class="absolute bottom-3 left-3 z-10 px-3 py-1 rounded-full bg-[#0F1020]/75 backdrop-blur-md border border-white/10 text-xs font-semibold text-white flex items-center gap-1.5"
            >
              <span class="w-2 h-2 rounded-full bg-mint animate-pulse"></span>
              <span>{{ partnerName }}</span>
            </div>

            <!-- Fallback Avatar when remote video is not transmitting -->
            <div v-show="!remoteStream || !hasRemoteVideo" class="flex flex-col items-center gap-2.5 px-4 text-center">
              <div class="w-20 h-20 rounded-full bg-gradient-to-tr from-primary to-coral flex items-center justify-center text-white shadow-glow">
                <AppIcon :name="isMaskMode ? 'mask' : 'sparkles'" class="w-9 h-9" />
              </div>
              <span class="text-xs text-text-muted font-medium">{{ partnerName }}</span>
              <span v-if="isConnected" class="text-[11px] text-mint font-semibold inline-flex items-center gap-1.5">
                <span class="w-1.5 h-1.5 rounded-full bg-mint"></span>
                <span>Peer Connected</span>
              </span>
              <span v-else-if="isConnecting" class="text-[11px] text-gold font-semibold animate-pulse">
                {{ inviteUrl ? 'Waiting for your friend to join...' : 'Connecting...' }}
              </span>

              <!-- Shareable Private Room Invite Card -->
              <div
                v-if="inviteUrl && !isConnected"
                class="mt-3 w-full max-w-sm rounded-2xl bg-[#1A1B33]/90 border border-[#8B7CFF]/40 p-3.5 shadow-xl"
              >
                <div class="text-[11px] font-semibold text-white flex items-center justify-center gap-1.5 mb-2">
                  <AppIcon name="link" class="w-3.5 h-3.5 text-[#5EEAD4]" />
                  <span>Share this private room link</span>
                </div>
                <div class="flex items-center gap-2 bg-[#0F1020] border border-[#34376A] rounded-xl px-2.5 py-1.5">
                  <span class="text-[11px] text-[#A9A6CC] truncate flex-1 text-left font-mono">{{ inviteUrl }}</span>
                  <button
                    type="button"
                    @click="copyInviteLink"
                    class="px-2.5 py-1 rounded-lg bg-[#8B7CFF] hover:opacity-90 text-white text-[11px] font-semibold inline-flex items-center gap-1 shrink-0 transition"
                  >
                    <AppIcon :name="copiedInvite ? 'check' : 'copy'" class="w-3 h-3" />
                    <span>{{ copiedInvite ? 'Copied' : 'Copy' }}</span>
                  </button>
                </div>
              </div>
            </div>

            <!-- Mutual Consent Blur Overlay per 08-workflow.md Section 2 -->
            <div
              v-if="!strangerUnblurred && room.type !== 'text' && remoteStream && hasRemoteVideo"
              class="absolute inset-0 bg-surface/50 backdrop-blur-sm flex flex-col items-center justify-center p-4 text-center z-10"
            >
              <AppIcon name="lock" class="w-6 h-6 text-white mb-2" />
              <p class="text-xs text-white font-medium drop-shadow mb-3">Camera detected! Starts blurred for comfort</p>
              <button
                @click="strangerUnblurred = true"
                class="px-4 py-2 rounded-pill bg-mint text-[#0F1020] text-xs font-semibold shadow-glow hover:opacity-90 active:scale-95 transition"
              >
                Tap to Reveal Video
              </button>
            </div>
          </div>

          <!-- Self PIP Tile (Larger Mirrored Preview) -->
          <div
            v-if="room.type !== 'text'"
            class="absolute bottom-5 right-5 w-32 h-24 sm:w-44 sm:h-32 rounded-2xl bg-surface border-2 border-[#8B7CFF]/50 shadow-2xl flex flex-col items-center justify-center text-xs text-text-muted z-20 overflow-hidden"
          >
            <video
              v-show="localStream && isCamActive"
              ref="localVideoRef"
              autoplay
              playsinline
              muted
              class="w-full h-full object-cover -scale-x-100"
            ></video>
            <div v-show="!localStream || !isCamActive" class="flex flex-col items-center p-1 text-center">
              <span class="font-semibold text-[11px] text-white">You</span>
              <span class="text-[9px] text-[#A9A6CC]">No Camera</span>
            </div>
          </div>

          <!-- Breathing Activity Overlay if Active -->
          <div
            v-if="activeActivity === 'breathing'"
            class="absolute inset-0 bg-bg/85 backdrop-blur-md z-20 flex flex-col items-center justify-center p-6 text-center"
          >
            <div
              :class="[
                'w-36 h-36 rounded-full border-4 border-mint flex items-center justify-center transition-all duration-1000 shadow-glow',
                breathPhase === 'Inhale' ? 'scale-125 bg-mint/20' : breathPhase === 'Hold' ? 'scale-125 bg-mint/30' : 'scale-90 bg-mint/5'
              ]"
            >
              <span class="text-lg font-bold font-display text-mint">{{ breathPhase }}</span>
            </div>
            <p class="text-xs text-text-muted mt-6">30-Second Breathing Sync with Stranger</p>
            <button
              @click="toggleBreathing"
              class="mt-4 px-4 py-1.5 rounded-pill border border-border text-xs text-text-muted hover:text-text-base"
            >
              Close Activity
            </button>
          </div>

          <!-- Doodle Board Overlay if Active -->
          <div
            v-if="activeActivity === 'doodle'"
            class="absolute inset-0 bg-[#0F1020]/90 backdrop-blur-md z-20 flex flex-col items-center justify-center p-4 sm:p-6"
          >
            <div class="w-full max-w-md relative">
              <button
                @click="activeActivity = 'none'"
                aria-label="Close Doodle Board"
                class="absolute -top-3 -right-3 w-7 h-7 rounded-full bg-[#24264A] text-white border border-[#34376A] flex items-center justify-center text-xs z-30 hover:bg-danger transition cursor-pointer"
              >
                <AppIcon name="x" class="w-3.5 h-3.5" />
              </button>
              <DoodleBoard :room-id="room.id" />
            </div>
          </div>

          <!-- Trivia Duel Overlay if Active -->
          <div
            v-if="activeActivity === 'trivia'"
            class="absolute inset-0 bg-[#0F1020]/90 backdrop-blur-md z-20 flex flex-col items-center justify-center p-4 sm:p-6"
          >
            <div class="w-full max-w-md relative">
              <button
                @click="activeActivity = 'none'"
                aria-label="Close Trivia Duel"
                class="absolute -top-3 -right-3 w-7 h-7 rounded-full bg-[#24264A] text-white border border-[#34376A] flex items-center justify-center text-xs z-30 hover:bg-danger transition cursor-pointer"
              >
                <AppIcon name="x" class="w-3.5 h-3.5" />
              </button>
              <TriviaDuel :room-id="room.id" />
            </div>
          </div>

          <!-- Activities Drawer Modal -->
          <div
            v-if="showActivities"
            class="absolute inset-0 bg-[#0F1020]/80 backdrop-blur-md z-30 flex items-center justify-center p-4"
          >
            <div class="bg-[#1A1B33] border border-[#34376A] rounded-2xl max-w-sm w-full p-5 shadow-2xl relative">
              <div class="flex items-center justify-between pb-3 border-b border-[#34376A]/50 mb-4">
                <span class="text-xs font-bold text-white uppercase tracking-wider flex items-center gap-1.5">
                  <AppIcon name="gamepad" class="w-4 h-4 text-[#8B7CFF]" />
                  <span>Shared Activities</span>
                </span>
                <button @click="showActivities = false" aria-label="Close" class="text-xs text-[#A9A6CC] hover:text-white p-1 cursor-pointer">
                  <AppIcon name="x" class="w-4 h-4" />
                </button>
              </div>

              <div class="grid grid-cols-2 gap-2.5">
                <button
                  @click="activeActivity = 'doodle'; showActivities = false;"
                  class="p-3 rounded-xl bg-[#24264A] hover:bg-[#8B7CFF]/20 border border-[#34376A] hover:border-[#8B7CFF] text-left transition group cursor-pointer"
                >
                  <AppIcon name="palette" class="w-5 h-5 text-[#8B7CFF] mb-1.5 group-hover:scale-110 transition-transform" />
                  <div class="text-xs font-bold text-white">Doodle Board</div>
                  <div class="text-[10px] text-[#A9A6CC]">Draw together live</div>
                </button>

                <button
                  @click="activeActivity = 'trivia'; showActivities = false;"
                  class="p-3 rounded-xl bg-[#24264A] hover:bg-gold/20 border border-[#34376A] hover:border-gold text-left transition group cursor-pointer"
                >
                  <AppIcon name="gamepad" class="w-5 h-5 text-gold mb-1.5 group-hover:scale-110 transition-transform" />
                  <div class="text-xs font-bold text-white">Trivia Duel</div>
                  <div class="text-[10px] text-[#A9A6CC]">Friendly quiz duel</div>
                </button>

                <button
                  @click="toggleBreathing(); showActivities = false;"
                  class="p-3 rounded-xl bg-[#24264A] hover:bg-mint/20 border border-[#34376A] hover:border-mint text-left transition group cursor-pointer"
                >
                  <AppIcon name="wind" class="w-5 h-5 text-mint mb-1.5 group-hover:scale-110 transition-transform" />
                  <div class="text-xs font-bold text-white">Breathe Sync</div>
                  <div class="text-[10px] text-[#A9A6CC]">30-sec calm reset</div>
                </button>

                <button
                  @click="nextIcebreaker(); showActivities = false;"
                  class="p-3 rounded-xl bg-[#24264A] hover:bg-coral/20 border border-[#34376A] hover:border-coral text-left transition group cursor-pointer"
                >
                  <AppIcon name="lightbulb" class="w-5 h-5 text-coral mb-1.5 group-hover:scale-110 transition-transform" />
                  <div class="text-xs font-bold text-white">Icebreaker</div>
                  <div class="text-[10px] text-[#A9A6CC]">Conversation starter</div>
                </button>
              </div>
            </div>
          </div>
        </div>
      </section>

      <!-- Chat & Interactive Drawer Section -->
      <section class="w-full md:w-80 lg:w-96 border-t md:border-t-0 md:border-l border-border bg-surface flex flex-col justify-between shrink-0 h-72 md:h-full">
        <!-- Shared Interests Match Banner -->
        <div
          v-if="sharedInterests && sharedInterests.length > 0"
          class="px-4 py-2 border-b border-primary/30 bg-primary/10 flex items-center flex-wrap gap-1.5"
        >
          <span class="text-[10px] uppercase tracking-wider font-bold text-[#D6D2FF] inline-flex items-center gap-1 mr-1">
            <AppIcon name="tag" class="w-3 h-3 text-[#8B7CFF]" />
            <span>You both like</span>
          </span>
          <span
            v-for="tag in sharedInterests"
            :key="tag"
            class="px-2 py-0.5 rounded-full bg-primary/20 border border-primary/40 text-[10px] font-semibold text-white"
          >
            #{{ tag }}
          </span>
        </div>

        <!-- Auto-Icebreaker Card (breaks awkward silence immediately) -->
        <div class="px-4 py-2.5 border-b border-border/60 bg-surface-2/60 flex items-start justify-between gap-2">
          <div class="min-w-0">
            <span class="text-[10px] uppercase tracking-wider font-bold text-mint inline-flex items-center gap-1">
              <AppIcon name="lightbulb" class="w-3.5 h-3.5" />
              <span>Icebreaker</span>
            </span>
            <p class="text-xs text-text-base leading-snug mt-0.5">{{ currentStarterPrompt }}</p>
          </div>
          <button
            type="button"
            @click="rerollStarterPrompt"
            title="New Icebreaker"
            class="p-1.5 rounded-lg bg-white/5 hover:bg-primary/20 text-text-muted hover:text-white spring-interactive shrink-0"
          >
            <AppIcon name="shuffle" class="w-3.5 h-3.5" />
          </button>
        </div>

        <!-- Messages stream -->
        <div class="flex-1 overflow-y-auto p-4 space-y-3">
          <div
            v-for="(m, i) in messages"
            :key="i"
            :class="[
              'flex flex-col text-xs',
              m.sender === 'you' ? 'items-end' : m.sender === 'system' ? 'items-center' : 'items-start'
            ]"
          >
            <div
              v-if="m.sender === 'system'"
              class="py-1 px-3 rounded-pill bg-surface-2 border border-border text-[11px] text-text-muted text-center"
            >
              {{ m.text }}
            </div>
            <div
              v-else
              :class="[
                'max-w-[80%] rounded-card px-3.5 py-2 leading-relaxed',
                m.sender === 'you' ? 'bg-primary text-white rounded-br-none' : 'bg-surface-2 text-text-base border border-border rounded-bl-none'
              ]"
            >
              {{ m.text }}
            </div>
          </div>

          <!-- Live Typing Indicator -->
          <div v-if="partnerIsTyping" class="flex items-center gap-1.5 text-[11px] text-mint animate-pulse pl-1">
            <span>{{ partnerName }} is typing</span>
            <span class="tracking-widest">...</span>
          </div>
        </div>

        <!-- Floating Quick Reactions Bar (broadcasts live to both peers) -->
        <div class="px-4 py-1.5 border-t border-border/50 flex items-center justify-between bg-surface-2/40">
          <button
            v-for="r in reactionOptions"
            :key="r.key"
            type="button"
            @click="sendReaction(r.key)"
            :title="r.label"
            :class="['spring-interactive p-1.5 rounded-lg hover:bg-white/10 transition', r.colorClass]"
          >
            <AppIcon :name="r.key" class="w-4 h-4" />
          </button>
        </div>

        <!-- Chat Input Bar -->
        <form @submit.prevent="sendMessage" class="p-3 border-t border-border flex items-center gap-2">
          <input
            v-model="inputMessage"
            @input="handleTypingInput"
            type="text"
            placeholder="Type a calm message..."
            class="flex-1 bg-surface-2 border border-border rounded-input px-3 py-2 text-xs text-text-base placeholder-text-muted focus:outline-none focus:border-primary transition"
          />
          <button
            type="submit"
            aria-label="Send message"
            class="w-8 h-8 rounded-full bg-primary text-white flex items-center justify-center shrink-0 hover:opacity-90 active:scale-95 transition"
          >
            <AppIcon name="arrow-right" class="w-4 h-4" />
          </button>
        </form>
      </section>
    </main>

    <!-- Bottom Controls Bar (Activities, Mic, Cam, Mask, Keep, Report per 06-ui-ux-structure.md) -->
    <footer class="h-16 px-4 bg-surface border-t border-border flex items-center justify-between z-20 shrink-0">
      <div class="flex items-center gap-2">
        <!-- Media Controls for Video/Mask mode (icon-only circular controls) -->
        <template v-if="room.type !== 'text'">
          <button
            type="button"
            @click="toggleMic"
            :title="isMicActive ? 'Mute microphone' : 'Unmute microphone'"
            :aria-label="isMicActive ? 'Mute microphone' : 'Unmute microphone'"
            :aria-pressed="!isMicActive"
            :class="[
              'w-10 h-10 rounded-full border transition flex items-center justify-center spring-interactive shrink-0',
              isMicActive
                ? 'bg-surface-2 border-border text-text-base hover:border-primary hover:text-white'
                : 'bg-danger/15 border-danger text-danger hover:bg-danger/25'
            ]"
          >
            <AppIcon :name="isMicActive ? 'mic' : 'mic-off'" class="w-4 h-4" />
          </button>

          <button
            type="button"
            @click="toggleCam"
            :title="isCamActive ? 'Turn camera off' : 'Turn camera on'"
            :aria-label="isCamActive ? 'Turn camera off' : 'Turn camera on'"
            :aria-pressed="!isCamActive"
            :class="[
              'w-10 h-10 rounded-full border transition flex items-center justify-center spring-interactive shrink-0',
              isCamActive
                ? 'bg-surface-2 border-border text-text-base hover:border-primary hover:text-white'
                : 'bg-danger/15 border-danger text-danger hover:bg-danger/25'
            ]"
          >
            <AppIcon :name="isCamActive ? 'video' : 'video-off'" class="w-4 h-4" />
          </button>

          <button
            @click="toggleMask"
            :class="[
              'px-3 py-1.5 rounded-pill border text-xs font-medium transition flex items-center gap-1.5',
              isMaskMode ? 'bg-coral text-white border-coral font-semibold shadow-glow' : 'bg-surface-2 border-border text-text-muted'
            ]"
          >
            <AppIcon name="mask" class="w-3.5 h-3.5" />
            <span>Mask</span>
          </button>
        </template>

        <button
          @click="toggleBreathing"
          :class="[
            'px-3 py-1.5 rounded-pill border text-xs font-medium transition flex items-center gap-1.5',
            activeActivity === 'breathing' ? 'bg-mint text-[#0F1020] border-mint font-semibold shadow-glow' : 'bg-surface-2 border-border text-text-muted'
          ]"
        >
          <AppIcon name="wind" class="w-3.5 h-3.5" />
          <span>Breathe</span>
        </button>

        <button
          @click="nextIcebreaker"
          class="px-3 py-1.5 rounded-pill bg-surface-2 border border-border text-xs text-text-muted hover:border-coral hover:text-coral transition flex items-center gap-1.5"
        >
          <AppIcon name="lightbulb" class="w-3.5 h-3.5" />
          <span>Icebreaker</span>
        </button>
      </div>

      <div class="flex items-center gap-2">
        <button
          @click="showPostCall = true"
          class="px-3.5 py-1.5 rounded-pill border border-border text-xs text-text-muted hover:border-coral hover:text-coral transition"
        >
          Keep as...
        </button>
        <button
          @click="handleReport"
          class="px-2.5 py-1.5 rounded-pill text-xs text-text-muted hover:text-danger transition"
        >
          Report
        </button>
      </div>
    </footer>

    <!-- Post-Call Modal (Stress-relief rating & Keep system per 01-context.md & 06-ui-ux-structure.md) -->
    <div
      v-if="showPostCall"
      class="fixed inset-0 z-50 bg-bg/85 backdrop-blur-md flex items-center justify-center p-4 animate-fade-in"
    >
      <div class="bg-surface border border-border rounded-card max-w-md w-full p-6 text-center brand-glow relative">
        <BrandLogo size="sm" :animated="false" />
        <h3 class="text-base font-display font-bold mt-3">
          {{ endReason === 'leave' ? `${partnerName} drifted away` : 'Room Ended' }}
        </h3>
        <p class="text-xs text-text-muted mt-1">You spent {{ formatTimer(seconds) }} in {{ room.vibe }} vibe.</p>

        <!-- Stress relief score (feeds core PRD metric: "I feel lighter") -->
        <div class="my-6">
          <span class="text-xs uppercase font-semibold text-text-muted tracking-wider">How do you feel right now?</span>
          <div class="flex justify-center gap-3 mt-3">
            <button
              v-for="(m, index) in postCallMoods"
              :key="m.label"
              @click="selectedMood = index + 1"
              :title="m.label"
              :class="[
                'w-11 h-11 rounded-full border transition flex items-center justify-center',
                selectedMood === index + 1 ? 'border-primary bg-primary/20 text-white scale-110 shadow-glow' : 'border-border bg-surface-2 text-text-muted opacity-80 hover:text-white'
              ]"
            >
              <AppIcon :name="m.icon" class="w-5 h-5" />
            </button>
          </div>
          <span class="text-[11px] text-text-muted mt-2 block">
            {{ selectedMood ? 'Thank you! Your feedback keeps Emiringkay calm.' : 'Select a mood' }}
          </span>
        </div>

        <!-- Keep as... section -->
        <div class="border-t border-border pt-5 pb-2 text-left">
          <span class="text-xs font-semibold text-text-base block mb-2">Want to Keep this connection?</span>
          <div class="grid grid-cols-2 gap-2 text-xs">
            <button
              @click="sendKeep('friend')"
              :class="[
                'p-2.5 rounded-input border transition text-left flex items-center gap-2.5',
                selectedKeep === 'friend' ? 'border-mint bg-mint/15 text-mint font-semibold' : 'border-border bg-surface-2 text-text-muted'
              ]"
            >
              <AppIcon name="leaf" class="w-4 h-4 text-mint shrink-0" />
              <div>
                <div class="font-medium">Friend</div>
                <div class="text-[10px] opacity-75">Casual chats</div>
              </div>
            </button>

            <button
              @click="sendKeep('rival')"
              :class="[
                'p-2.5 rounded-input border transition text-left flex items-center gap-2.5',
                selectedKeep === 'rival' ? 'border-gold bg-gold/15 text-gold font-semibold' : 'border-border bg-surface-2 text-text-muted'
              ]"
            >
              <AppIcon name="gamepad" class="w-4 h-4 text-gold shrink-0" />
              <div>
                <div class="font-medium">Rival</div>
                <div class="text-[10px] opacity-75">Game & trivia duels</div>
              </div>
            </button>

            <button
              @click="sendKeep('spark')"
              :class="[
                'p-2.5 rounded-input border transition text-left flex items-center gap-2.5',
                selectedKeep === 'spark' ? 'border-coral bg-coral/15 text-coral font-semibold' : 'border-border bg-surface-2 text-text-muted'
              ]"
            >
              <AppIcon name="sparkles" class="w-4 h-4 text-coral shrink-0" />
              <div>
                <div class="font-medium">Spark</div>
                <div class="text-[10px] opacity-75">Romantic mutual opt-in</div>
              </div>
            </button>

            <button
              @click="sendKeep('confidant')"
              :class="[
                'p-2.5 rounded-input border transition text-left flex items-center gap-2.5',
                selectedKeep === 'confidant' ? 'border-[#7FB3FF] bg-[#7FB3FF]/15 text-[#7FB3FF] font-semibold' : 'border-border bg-surface-2 text-text-muted'
              ]"
            >
              <AppIcon name="cloud" class="w-4 h-4 text-[#7FB3FF] shrink-0" />
              <div>
                <div class="font-medium">Confidant</div>
                <div class="text-[10px] opacity-75">Safe person to vent to</div>
              </div>
            </button>
          </div>

          <p v-if="keepSent" class="text-[11px] text-mint mt-2 text-center inline-flex items-center justify-center gap-1 w-full">
            <AppIcon name="check" class="w-3.5 h-3.5" />
            <span>Keep request recorded. If mutual, they will appear in your Circle!</span>
          </p>
        </div>

        <!-- Next / Exit Action Buttons -->
        <div class="mt-6 flex items-center gap-3">
          <button
            @click="handleNextMatch"
            class="flex-1 py-3 rounded-pill bg-primary text-white font-semibold text-xs shadow-glow hover:opacity-90 transition inline-flex items-center justify-center gap-1.5"
          >
            <span>Meet Someone Next</span>
            <AppIcon name="arrow-right" class="w-3.5 h-3.5" />
          </button>
        </div>
      </div>
    </div>

  </div>
</template>

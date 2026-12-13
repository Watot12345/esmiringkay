<script setup lang="ts">
import { ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import BrandLogo from './BrandLogo.vue';
import AppIcon from './AppIcon.vue';

interface Props {
  statusText?: string;
  secondsWaiting?: number;
  showCompanionOption?: boolean;
  showInviteOption?: boolean;
}

withDefaults(defineProps<Props>(), {
  statusText: 'Connecting to the Plaza...',
  secondsWaiting: 0,
  showCompanionOption: false,
  showInviteOption: true,
});

const emit = defineEmits<{
  (e: 'cancel'): void;
  (e: 'matchCompanion'): void;
  (e: 'createInvite'): void;
  (e: 'notifyEnabled'): void;
}>();

const notificationsSupported = typeof window !== 'undefined' && 'Notification' in window;
const notifyState = ref<'idle' | 'granted' | 'denied'>(
  notificationsSupported && Notification.permission === 'granted'
    ? 'granted'
    : notificationsSupported && Notification.permission === 'denied'
      ? 'denied'
      : 'idle'
);

async function enableMatchNotification() {
  if (!notificationsSupported) return;
  try {
    const result = await Notification.requestPermission();
    notifyState.value = result === 'granted' ? 'granted' : 'denied';
    if (result === 'granted') {
      emit('notifyEnabled');
    }
  } catch {
    notifyState.value = 'denied';
  }
}
</script>

<template>
  <div class="fixed inset-0 z-50 bg-[#0F1020] flex flex-col items-center justify-center select-none overflow-hidden px-4">
    <!-- Ambient glowing backdrop -->
    <div class="absolute w-72 h-72 rounded-full bg-[#8B7CFF]/15 blur-3xl pointer-events-none -translate-y-8 animate-pulse"></div>
    <div class="absolute w-60 h-60 rounded-full bg-[#FF8A7A]/10 blur-3xl pointer-events-none translate-y-8"></div>

    <!-- Animated Kissing Bubbles Logo Mark -->
    <div class="relative z-10 flex flex-col items-center max-w-sm w-full text-center">
      <BrandLogo size="lg" :animated="true" :show-wordmark="true" />

      <!-- Minimal calm status indicator -->
      <div class="mt-6 flex flex-col items-center gap-2.5 w-full">
        <p class="text-xs text-[#A9A6CC] font-medium tracking-wide">
          {{ statusText }}
        </p>

        <div class="w-36 h-1 bg-[#1A1B33] rounded-full overflow-hidden border border-[#34376A]/40">
          <div class="h-full bg-gradient-to-r from-[#8B7CFF] via-[#5EEAD4] to-[#FF8A7A] rounded-full w-1/2 animate-[pulse_1.5s_ease-in-out_infinite]"></div>
        </div>

        <p v-if="secondsWaiting > 0" class="text-[11px] text-[#A9A6CC]/60 font-mono">
          Waiting {{ secondsWaiting }}s
        </p>
      </div>

      <!-- Action buttons -->
      <div class="mt-6 flex flex-col items-center gap-2.5 w-full">
        <button
          v-if="notificationsSupported && notifyState !== 'denied'"
          type="button"
          @click="enableMatchNotification"
          :disabled="notifyState === 'granted'"
          :class="[
            'w-full max-w-xs py-2 px-4 rounded-full border text-xs font-semibold transition flex items-center justify-center gap-1.5',
            notifyState === 'granted'
              ? 'bg-[#5EEAD4]/15 border-[#5EEAD4]/40 text-[#5EEAD4] cursor-default'
              : 'bg-[#1A1B33] hover:bg-[#24264A] border-[#34376A] hover:border-[#5EEAD4] text-[#D6D2FF] hover:text-white active:scale-95'
          ]"
        >
          <AppIcon :name="notifyState === 'granted' ? 'check' : 'bell'" class="w-3.5 h-3.5" />
          <span>{{ notifyState === 'granted' ? 'Alert Armed — Feel Free to Switch Tabs' : 'Notify Me When Matched' }}</span>
        </button>

        <div v-if="showInviteOption && secondsWaiting >= 3" class="flex items-center gap-2 w-full max-w-xs">
          <button
            type="button"
            @click="$emit('createInvite')"
            class="flex-1 py-2 px-3 rounded-full bg-[#1A1B33] hover:bg-[#24264A] border border-[#8B7CFF]/40 text-white text-xs font-semibold transition active:scale-95 flex items-center justify-center gap-1.5"
          >
            <AppIcon name="link" class="w-3.5 h-3.5 text-[#8B7CFF]" />
            <span>Invite a Friend</span>
          </button>

          <Link
            href="/plaza"
            class="flex-1 py-2 px-3 rounded-full bg-[#1A1B33] hover:bg-[#24264A] border border-[#5EEAD4]/40 text-white text-xs font-semibold transition active:scale-95 flex items-center justify-center gap-1.5"
          >
            <AppIcon name="compass" class="w-3.5 h-3.5 text-[#5EEAD4]" />
            <span>Join Plaza</span>
          </Link>
        </div>

        <button
          v-if="showCompanionOption"
          @click="$emit('matchCompanion')"
          class="w-full max-w-xs py-2 px-4 rounded-full bg-[#1A1B33] hover:bg-[#24264A] border border-[#8B7CFF]/50 text-white text-xs font-semibold shadow-md transition transform active:scale-95 flex items-center justify-center gap-1.5"
        >
          <AppIcon name="sparkles" class="w-3.5 h-3.5 text-[#8B7CFF]" />
          <span>Match with Test Companion</span>
        </button>

        <button
          @click="$emit('cancel')"
          class="text-xs text-[#A9A6CC]/70 hover:text-white transition py-1.5 px-4 rounded-full hover:bg-white/5 active:scale-95"
        >
          Cancel & Return Home
        </button>
      </div>
    </div>
  </div>
</template>

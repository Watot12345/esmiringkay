import { ref } from 'vue';

export function useSoundEffects() {
  const isMuted = ref<boolean>(
    typeof window !== 'undefined' && localStorage.getItem('emiringkay_muted') === '1'
  );

  let audioCtx: AudioContext | null = null;

  function getContext(): AudioContext | null {
    if (typeof window === 'undefined' || isMuted.value) return null;
    const AudioCtx = window.AudioContext || (window as any).webkitAudioContext;
    if (!AudioCtx) return null;
    if (!audioCtx) {
      audioCtx = new AudioCtx();
    }
    if (audioCtx.state === 'suspended') {
      audioCtx.resume().catch(() => {});
    }
    return audioCtx;
  }

  function playTone(freq: number, duration = 0.12, type: OscillatorType = 'sine', gainValue = 0.06, delay = 0) {
    const ctx = getContext();
    if (!ctx) return;

    const now = ctx.currentTime + delay;
    const osc = ctx.createOscillator();
    const gain = ctx.createGain();

    osc.type = type;
    osc.frequency.setValueAtTime(freq, now);

    gain.gain.setValueAtTime(0.0001, now);
    gain.gain.exponentialRampToValueAtTime(gainValue, now + 0.015);
    gain.gain.exponentialRampToValueAtTime(0.0001, now + duration);

    osc.connect(gain);
    gain.connect(ctx.destination);

    osc.start(now);
    osc.stop(now + duration + 0.02);
  }

  function playMatch() {
    playTone(523.25, 0.14, 'sine', 0.07, 0);
    playTone(659.25, 0.14, 'sine', 0.07, 0.09);
    playTone(783.99, 0.22, 'sine', 0.08, 0.18);
  }

  function playMessage() {
    playTone(660, 0.09, 'triangle', 0.05, 0);
  }

  function playReaction() {
    playTone(880, 0.08, 'sine', 0.04, 0);
    playTone(1046.5, 0.1, 'sine', 0.04, 0.05);
  }

  function playKeep() {
    playTone(587.33, 0.12, 'sine', 0.06, 0);
    playTone(880, 0.2, 'sine', 0.07, 0.1);
  }

  function toggleMute() {
    isMuted.value = !isMuted.value;
    if (typeof window !== 'undefined') {
      localStorage.setItem('emiringkay_muted', isMuted.value ? '1' : '0');
    }
  }

  return {
    isMuted,
    toggleMute,
    playMatch,
    playMessage,
    playReaction,
    playKeep,
  };
}

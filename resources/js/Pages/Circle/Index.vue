<script setup lang="ts">
import { ref, computed } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import BrandLogo from '../../Components/BrandLogo.vue';
import AppIcon, { type IconName } from '../../Components/AppIcon.vue';

interface ConnectionItem {
  id: number;
  type: 'friend' | 'rival' | 'spark' | 'confidant';
  partner: {
    id: number;
    name: string;
    avatar?: string;
  };
  last_message?: {
    body: string;
    time: string;
    is_me: boolean;
  };
  is_online?: boolean;
}

interface Props {
  connections: ConnectionItem[];
}

const props = defineProps<Props>();
const page = usePage();
const authUser = computed(() => (page.props.auth as { user?: { id: number; display_name: string; is_guest: boolean } | null })?.user ?? null);

type FilterType = 'all' | 'friend' | 'rival' | 'spark' | 'confidant';
const activeFilter = ref<FilterType>('all');

const accountDialogRef = ref<HTMLDialogElement | null>(null);
const authTab = ref<'claim' | 'login'>('claim');
const formDisplayName = ref(authUser.value?.display_name ?? '');
const formEmail = ref('');
const formPassword = ref('');
const formError = ref<string | null>(null);
const isSubmitting = ref(false);

function openAccountDialog(tab: 'claim' | 'login' = 'claim') {
  authTab.value = tab;
  formError.value = null;
  if (tab === 'claim' && !formDisplayName.value) {
    formDisplayName.value = authUser.value?.display_name ?? '';
  }
  accountDialogRef.value?.showModal();
}

function closeAccountDialog() {
  accountDialogRef.value?.close();
}

async function submitAccountForm() {
  formError.value = null;
  isSubmitting.value = true;
  const endpoint = authTab.value === 'claim' ? '/account/claim' : '/account/login';
  const payload = authTab.value === 'claim'
    ? { display_name: formDisplayName.value, email: formEmail.value, password: formPassword.value }
    : { email: formEmail.value, password: formPassword.value };

  try {
    const res = await fetch(endpoint, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-CSRF-TOKEN': (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content || '',
      },
      body: JSON.stringify(payload),
    });

    const data = await res.json();
    if (!res.ok) {
      formError.value = data.message || 'Please check your details and try again.';
      return;
    }

    closeAccountDialog();
    router.reload();
  } catch {
    formError.value = 'Network error. Please try again.';
  } finally {
    isSubmitting.value = false;
  }
}

const filteredConnections = computed(() => {
  if (activeFilter.value === 'all') return props.connections;
  return props.connections.filter((c) => c.type === activeFilter.value);
});

const filters: Array<{ id: FilterType; label: string; icon: IconName; color?: string }> = [
  { id: 'all', label: 'All Keeps', icon: 'circle-dot' },
  { id: 'friend', label: 'Friends', icon: 'leaf', color: 'text-mint' },
  { id: 'rival', label: 'Rivals', icon: 'gamepad', color: 'text-gold' },
  { id: 'spark', label: 'Sparks', icon: 'sparkles', color: 'text-coral' },
  { id: 'confidant', label: 'Confidants', icon: 'cloud', color: 'text-[#7FB3FF]' },
];

function getBadgeStyle(type: string) {
  switch (type) {
    case 'friend':
      return 'bg-mint/15 text-mint border-mint/30';
    case 'rival':
      return 'bg-gold/15 text-gold border-gold/30';
    case 'spark':
      return 'bg-coral/15 text-coral border-coral/30';
    case 'confidant':
      return 'bg-[#7FB3FF]/15 text-[#7FB3FF] border-[#7FB3FF]/30';
    default:
      return 'bg-surface text-text-muted border-border';
  }
}
</script>

<template>
  <div class="min-h-screen bg-[#0F1020] text-[#F4F2FF] flex flex-col justify-between font-sans select-none relative overflow-x-hidden">
    
    <!-- Background Ambient Glows -->
    <div class="absolute -top-32 left-1/2 -translate-x-1/2 w-96 h-96 bg-[#8B7CFF]/15 rounded-full blur-[120px] pointer-events-none"></div>
    <div class="absolute bottom-10 right-10 w-72 h-72 bg-[#5EEAD4]/10 rounded-full blur-[100px] pointer-events-none"></div>

    <!-- Header Navigation -->
    <header class="w-full max-w-3xl mx-auto px-6 py-5 flex items-center justify-between border-b border-[#34376A]/40 relative z-10">
      <div class="flex items-center gap-3">
        <Link href="/" class="flex items-center gap-2 hover:opacity-80 transition">
          <BrandLogo size="xs" :animated="false" />
          <span class="text-sm font-bold tracking-tight text-white">Emiringkay</span>
        </Link>
        <span class="text-xs text-[#A9A6CC]/50">/</span>
        <span class="text-xs font-semibold text-[#8B7CFF]">Your Circle</span>
      </div>

      <div class="flex items-center gap-2">
        <Link
          href="/plaza"
          class="px-3 py-1.5 rounded-full text-xs font-semibold bg-[#1A1B33] border border-[#34376A] text-[#A9A6CC] hover:text-white hover:border-[#8B7CFF] transition flex items-center gap-1.5 shadow-sm"
        >
          <AppIcon name="compass" class="w-3.5 h-3.5 text-[#5EEAD4]" />
          <span>Plaza</span>
        </Link>
        <Link
          href="/"
          class="px-3.5 py-1.5 rounded-full text-xs font-semibold bg-[#1A1B33] border border-[#34376A] text-[#F4F2FF] hover:border-[#8B7CFF] transition flex items-center gap-1.5 shadow-sm"
        >
          <AppIcon name="sparkles" class="w-3.5 h-3.5 text-[#8B7CFF]" />
          <span>Meet</span>
        </Link>
      </div>
    </header>

    <!-- Main Content Container -->
    <main class="w-full max-w-3xl mx-auto px-4 py-8 flex-1 relative z-10">
      <!-- Optional Guest Account Claim Banner -->
      <div
        v-if="authUser?.is_guest"
        class="mb-6 p-4 rounded-2xl bg-[#1A1B33]/85 border border-[#8B7CFF]/35 flex flex-col sm:flex-row sm:items-center justify-between gap-3"
      >
        <div>
          <p class="text-xs font-bold text-white">Save your Circle across devices</p>
          <p class="text-[11px] text-[#A9A6CC] mt-0.5">
            You're browsing as <strong class="text-white">{{ authUser.display_name }}</strong>. Claim your handle so you never lose your Keeps.
          </p>
        </div>
        <div class="flex items-center gap-2 shrink-0">
          <button
            type="button"
            @click="openAccountDialog('claim')"
            class="px-3.5 py-1.5 rounded-full text-xs font-semibold bg-[#8B7CFF] hover:bg-[#7A6AEF] text-white transition"
          >
            Claim Handle
          </button>
          <button
            type="button"
            @click="openAccountDialog('login')"
            class="px-3 py-1.5 rounded-full text-xs font-medium border border-[#34376A] text-[#A9A6CC] hover:text-white transition"
          >
            Log In
          </button>
        </div>
      </div>

      <!-- Native Modal Dialog for Claiming / Logging In -->
      <dialog
        ref="accountDialogRef"
        aria-labelledby="account-dialog-title"
        class="m-auto w-full max-w-md rounded-3xl bg-[#1A1B33] text-[#F4F2FF] border border-[#34376A] p-6 shadow-2xl backdrop:bg-[#0F1020]/80 backdrop:backdrop-blur-sm"
      >
        <div class="flex items-center justify-between mb-4">
          <h2 id="account-dialog-title" class="text-base font-bold text-white">
            {{ authTab === 'claim' ? 'Claim Your Handle' : 'Welcome Back' }}
          </h2>
          <button
            type="button"
            @click="closeAccountDialog"
            aria-label="Close dialog"
            class="text-xs text-[#A9A6CC] hover:text-white p-1"
          >
            <AppIcon name="x" class="w-4 h-4" />
          </button>
        </div>

        <form @submit.prevent="submitAccountForm" class="space-y-3">
          <div v-if="authTab === 'claim'">
            <label for="claim-name" class="block text-xs text-[#A9A6CC] mb-1">Display Handle</label>
            <input
              id="claim-name"
              v-model="formDisplayName"
              type="text"
              required
              minlength="2"
              maxlength="40"
              class="w-full px-3.5 py-2 rounded-xl bg-[#0F1020] border border-[#34376A] text-sm text-white focus:border-[#8B7CFF] focus:outline-none"
            />
          </div>

          <div>
            <label for="claim-email" class="block text-xs text-[#A9A6CC] mb-1">Email</label>
            <input
              id="claim-email"
              v-model="formEmail"
              type="email"
              required
              autocomplete="email"
              class="w-full px-3.5 py-2 rounded-xl bg-[#0F1020] border border-[#34376A] text-sm text-white focus:border-[#8B7CFF] focus:outline-none"
            />
          </div>

          <div>
            <label for="claim-password" class="block text-xs text-[#A9A6CC] mb-1">Password</label>
            <input
              id="claim-password"
              v-model="formPassword"
              type="password"
              required
              minlength="8"
              :autocomplete="authTab === 'claim' ? 'new-password' : 'current-password'"
              class="w-full px-3.5 py-2 rounded-xl bg-[#0F1020] border border-[#34376A] text-sm text-white focus:border-[#8B7CFF] focus:outline-none"
            />
          </div>

          <p v-if="formError" role="alert" class="text-xs text-danger">{{ formError }}</p>

          <div class="pt-2 flex items-center justify-end gap-2">
            <button
              type="button"
              @click="closeAccountDialog"
              class="px-4 py-2 rounded-xl text-xs text-[#A9A6CC] hover:text-white"
            >
              Cancel
            </button>
            <button
              type="submit"
              :disabled="isSubmitting"
              class="px-5 py-2 rounded-xl text-xs font-semibold bg-[#8B7CFF] hover:bg-[#7A6AEF] text-white disabled:opacity-50 transition"
            >
              {{ isSubmitting ? 'Saving...' : (authTab === 'claim' ? 'Save Account' : 'Log In') }}
            </button>
          </div>
        </form>
      </dialog>

      <!-- Circle Hero Intro -->
      <div class="mb-6">
        <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-white flex items-center gap-2">
          <AppIcon name="circle-dot" class="w-5 h-5 text-[#8B7CFF]" />
          <span>Your Circle of Keeps</span>
        </h1>
        <p class="text-xs sm:text-sm text-[#A9A6CC] mt-1">
          Good encounters you chose to keep. Chat, vent, or duel in friendly rivalry.
        </p>
      </div>

      <!-- Filter Chips Bar -->
      <div class="flex flex-wrap items-center gap-2 mb-6">
        <button
          v-for="filter in filters"
          :key="filter.id"
          @click="activeFilter = filter.id"
          :class="[
            'px-3.5 py-1.5 rounded-full text-xs font-medium border transition-all duration-200 flex items-center gap-1.5',
            activeFilter === filter.id
              ? 'bg-[#8B7CFF] text-white border-[#8B7CFF] shadow-[0_4px_16px_rgba(139,124,255,0.35)]'
              : 'bg-[#1A1B33]/80 text-[#A9A6CC] border-[#34376A]/60 hover:border-[#8B7CFF]/50 hover:text-white'
          ]"
        >
          <AppIcon :name="filter.icon" class="w-3.5 h-3.5" />
          <span>{{ filter.label }}</span>
        </button>
      </div>

      <!-- Connections List -->
      <div v-if="filteredConnections.length > 0" class="space-y-3">
        <Link
          v-for="conn in filteredConnections"
          :key="conn.id"
          :href="`/circle/${conn.id}`"
          class="block p-4 rounded-2xl bg-[#1A1B33]/80 hover:bg-[#24264A]/90 border border-[#34376A]/50 hover:border-[#8B7CFF]/60 transition-all duration-200 transform hover:-translate-y-0.5 shadow-lg group cursor-pointer"
        >
          <div class="flex items-center justify-between">
            <div class="flex items-center gap-3.5">
              <!-- Avatar with presence dot -->
              <div class="relative">
                <div class="w-12 h-12 rounded-full bg-gradient-to-tr from-[#8B7CFF] to-[#FF8A7A] flex items-center justify-center text-white shadow-md">
                  <AppIcon name="user" class="w-5 h-5" />
                </div>
                <span
                  v-if="conn.is_online"
                  class="absolute bottom-0 right-0 w-3.5 h-3.5 rounded-full bg-[#5EEAD4] border-2 border-[#1A1B33] shadow-[0_0_8px_#5EEAD4]"
                  title="Online right now"
                ></span>
              </div>

              <!-- Partner Name & Last Message -->
              <div>
                <div class="flex items-center gap-2">
                  <span class="text-sm font-bold text-white group-hover:text-[#8B7CFF] transition-colors">
                    {{ conn.partner.name }}
                  </span>
                  <span
                    :class="[
                      'px-2.5 py-0.5 rounded-full text-[10px] font-bold uppercase tracking-wider border',
                      getBadgeStyle(conn.type)
                    ]"
                  >
                    {{ conn.type }}
                  </span>
                </div>

                <p class="text-xs text-[#A9A6CC] mt-1 line-clamp-1">
                  <span v-if="conn.last_message">
                    <span v-if="conn.last_message.is_me" class="opacity-70">You: </span>
                    {{ conn.last_message.body }}
                  </span>
                  <span v-else class="italic opacity-60">Connected! Say hi to start chatting.</span>
                </p>
              </div>
            </div>

            <!-- Timestamp & Arrow -->
            <div class="flex items-center gap-3">
              <span v-if="conn.last_message" class="text-[11px] text-[#A9A6CC]/60 font-mono">
                {{ conn.last_message.time }}
              </span>
              <AppIcon name="arrow-right" class="w-4 h-4 text-[#A9A6CC]/40 group-hover:text-white transition-colors" />
            </div>
          </div>
        </Link>
      </div>

      <!-- Empty State -->
      <div
        v-else
        class="p-10 rounded-3xl bg-[#1A1B33]/50 border border-[#34376A]/40 text-center flex flex-col items-center justify-center my-6"
      >
        <div class="w-16 h-16 rounded-full bg-[#24264A] flex items-center justify-center text-[#8B7CFF] mb-4 shadow-inner">
          <AppIcon name="circle-dot" class="w-7 h-7" />
        </div>
        <h3 class="text-base font-bold text-white">Your Circle is waiting</h3>
        <p class="text-xs text-[#A9A6CC] max-w-sm mt-1 mb-6">
          When you have a great conversation in a Room, send a <strong class="text-white">Keep</strong>. If it's mutual, they will appear here as your Friend, Rival, Spark, or Confidant.
        </p>
        <Link
          href="/"
          class="px-6 py-3 rounded-full bg-gradient-to-r from-[#8B7CFF] to-[#FF8A7A] text-white font-bold text-xs shadow-[0_6px_24px_rgba(139,124,255,0.4)] hover:scale-105 active:scale-95 transition inline-flex items-center gap-2"
        >
          <span>Enter the Plaza</span>
          <AppIcon name="arrow-right" class="w-3.5 h-3.5" />
        </Link>
      </div>
    </main>

    <!-- Bottom Reassurance -->
    <footer class="w-full max-w-3xl mx-auto px-6 py-5 text-center text-[11px] text-[#A9A6CC]/50 border-t border-[#34376A]/30 relative z-10">
      Either side can end or mute a Keep at any time with one tap. Zero pressure.
    </footer>
  </div>
</template>

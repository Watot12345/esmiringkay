import { ref } from 'vue';

export function useWebRTC() {
  /** SDP must end with CRLF; guard against intermediaries trimming it. */
  function normalizeSdp(payload: any) {
    if (payload && typeof payload.sdp === 'string' && !payload.sdp.endsWith('\r\n')) {
      return { ...payload, sdp: payload.sdp.replace(/\s+$/, '') + '\r\n' };
    }
    return payload;
  }
  const localStream = ref<MediaStream | null>(null);
  const remoteStream = ref<MediaStream | null>(null);
  const isCamActive = ref(true);
  const isMicActive = ref(true);
  const isMaskMode = ref(false);
  const isConnecting = ref(false);
  const isConnected = ref(false);

  let peerConnection: RTCPeerConnection | null = null;
  let currentRoomId: string | null = null;
  let initiatorRole = false;
  let offerSent = false;
  let readyRetryTimer: ReturnType<typeof setInterval> | null = null;
  let signalSender: ((type: 'ready' | 'offer' | 'answer' | 'candidate', payload: any) => void) | null = null;
  const candidateQueue: any[] = [];
  const pendingSignals: Array<{
    signalType: 'ready' | 'offer' | 'answer' | 'candidate';
    payload: any;
    onAnswerCallback?: (answer: RTCSessionDescriptionInit) => void;
  }> = [];
  const remoteTracks: MediaStreamTrack[] = [];

  function stopReadyRetries() {
    if (readyRetryTimer) {
      clearInterval(readyRetryTimer);
      readyRetryTimer = null;
    }
  }

  async function flushCandidateQueue() {
    if (!peerConnection || !peerConnection.remoteDescription) return;
    while (candidateQueue.length > 0) {
      const candidate = candidateQueue.shift();
      try {
        await peerConnection.addIceCandidate(new RTCIceCandidate(candidate));
      } catch (e) {
        console.warn('Error flushing queued candidate:', e);
      }
    }
  }

  async function sendOffer() {
    if (!peerConnection || !signalSender) return;
    try {
      const offer = await peerConnection.createOffer({
        offerToReceiveAudio: true,
        offerToReceiveVideo: true,
      });
      await peerConnection.setLocalDescription(offer);
      offerSent = true;
      signalSender('offer', { type: offer.type, sdp: offer.sdp });
    } catch (err) {
      console.error('Failed to create/send WebRTC offer:', err);
    }
  }

  /**
   * Request user camera and microphone permissions.
   * Gracefully falls back to audio-only or receive-only if no camera is available.
   */
  async function startMedia(enableVideo = true, enableAudio = true, enableMask = false) {
    isMaskMode.value = enableMask;
    if (typeof navigator === 'undefined' || !navigator.mediaDevices?.getUserMedia) {
      isCamActive.value = false;
      isMicActive.value = false;
      return null;
    }

    // 1. Try requested video + audio
    if (enableVideo) {
      try {
        const stream = await navigator.mediaDevices.getUserMedia({
          video: { width: { ideal: 640 }, height: { ideal: 480 }, frameRate: { max: 30 } },
          audio: enableAudio,
        });
        localStream.value = stream;
        isCamActive.value = true;
        isMicActive.value = enableAudio;
        return stream;
      } catch (err: any) {
        console.warn('Camera not available or access denied. Falling back to audio-only...', err?.name || err);
        isCamActive.value = false;
      }
    }

    // 2. Fallback to audio-only if camera is absent or failed
    if (enableAudio) {
      try {
        const stream = await navigator.mediaDevices.getUserMedia({
          video: false,
          audio: true,
        });
        localStream.value = stream;
        isCamActive.value = false;
        isMicActive.value = true;
        return stream;
      } catch (err: any) {
        console.warn('Microphone not available or access denied.', err?.name || err);
        isMicActive.value = false;
      }
    }

    // 3. Receive-only fallback (e.g. PC without camera or mic)
    localStream.value = new MediaStream();
    isCamActive.value = false;
    isMicActive.value = false;
    return localStream.value;
  }

  /**
   * Initialize RTCPeerConnection with STUN/TURN credentials and ready handshake.
   */
  async function initPeerConnection(
    roomId: string,
    iceServers: RTCIceServer[],
    isInitiator: boolean,
    onSignalCallback?: (type: 'ready' | 'offer' | 'answer' | 'candidate', payload: any) => void
  ) {
    currentRoomId = roomId;
    initiatorRole = isInitiator;
    offerSent = false;
    isConnecting.value = true;
    signalSender = onSignalCallback || null;
    remoteTracks.length = 0;

    try {
      peerConnection = new RTCPeerConnection({
        iceServers: iceServers?.length ? iceServers : [{ urls: 'stun:stun.l.google.com:19302' }],
      });

      // Add local media tracks if available
      const localTracks = localStream.value ? localStream.value.getTracks() : [];
      localTracks.forEach((track) => {
        peerConnection?.addTrack(track, localStream.value!);
      });

      // Ensure transceivers exist to ALWAYS receive remote video and audio,
      // even if this device has no camera or microphone
      const transceivers = peerConnection.getTransceivers();
      const hasAudio = transceivers.some((t) => t.receiver.track?.kind === 'audio');
      const hasVideo = transceivers.some((t) => t.receiver.track?.kind === 'video');
      const hasLocalAudio = localTracks.some((t) => t.kind === 'audio');
      const hasLocalVideo = localTracks.some((t) => t.kind === 'video');

      if (!hasAudio) {
        peerConnection.addTransceiver('audio', {
          direction: hasLocalAudio ? 'sendrecv' : 'recvonly',
        });
      }
      if (!hasVideo) {
        peerConnection.addTransceiver('video', {
          direction: hasLocalVideo ? 'sendrecv' : 'recvonly',
        });
      }

      // Listen for remote media tracks — always create a fresh MediaStream ref for Vue reactivity
      peerConnection.ontrack = (event) => {
        if (event.track && !remoteTracks.some((t) => t.id === event.track.id)) {
          remoteTracks.push(event.track);
        }
        if (event.streams && event.streams[0]) {
          event.streams[0].getTracks().forEach((t) => {
            if (!remoteTracks.some((existing) => existing.id === t.id)) {
              remoteTracks.push(t);
            }
          });
        }
        remoteStream.value = new MediaStream(remoteTracks);
        isConnected.value = true;
        isConnecting.value = false;
        stopReadyRetries();
      };

      // Listen for local ICE candidates to relay to peer
      peerConnection.onicecandidate = (event) => {
        if (event.candidate && signalSender) {
          signalSender('candidate', event.candidate.toJSON());
        }
      };

      peerConnection.onconnectionstatechange = () => {
        const state = peerConnection?.connectionState;
        if (state === 'connected') {
          isConnected.value = true;
          isConnecting.value = false;
          stopReadyRetries();
        } else if (state === 'disconnected' || state === 'failed') {
          isConnected.value = false;
        }
      };

      // Flush any signals that arrived while the user was granting camera permission
      while (pendingSignals.length > 0) {
        const queued = pendingSignals.shift()!;
        await handleSignal(queued.signalType, queued.payload, queued.onAnswerCallback);
      }

      // Announce readiness so whichever peer arrived first/second synchronizes cleanly
      if (signalSender) {
        signalSender('ready', { initiator: isInitiator });

        let attempts = 0;
        stopReadyRetries();
        readyRetryTimer = setInterval(() => {
          attempts++;
          if (isConnected.value || !peerConnection || peerConnection.remoteDescription || attempts > 8) {
            stopReadyRetries();
            return;
          }
          signalSender?.('ready', { initiator: isInitiator, retry: attempts });
        }, 2000);
      }
    } catch (err) {
      console.error('Failed to initialize RTCPeerConnection:', err);
      isConnecting.value = false;
    }
  }

  /**
   * Process received ready handshake, SDP offer, answer, or ICE candidate from peer.
   */
  async function handleSignal(
    signalType: 'ready' | 'offer' | 'answer' | 'candidate',
    payload: any,
    onAnswerCallback?: (answer: RTCSessionDescriptionInit) => void
  ) {
    if (!peerConnection) {
      pendingSignals.push({ signalType, payload, onAnswerCallback });
      return;
    }

    try {
      if (signalType === 'ready') {
        if (initiatorRole && !peerConnection.remoteDescription && peerConnection.signalingState === 'stable') {
          await sendOffer();
        } else if (!initiatorRole && !peerConnection.remoteDescription && !offerSent && signalSender) {
          // Reply ready once so the initiator sends an offer if they joined before us
          if (!payload?.reply) {
            signalSender('ready', { initiator: false, reply: true });
          }
        }
        return;
      }

      if (signalType === 'offer') {
        stopReadyRetries();
        await peerConnection.setRemoteDescription(new RTCSessionDescription(normalizeSdp(payload)));
        await flushCandidateQueue();
        const answer = await peerConnection.createAnswer();
        await peerConnection.setLocalDescription(answer);

        const answerPayload = { type: answer.type, sdp: answer.sdp };
        if (onAnswerCallback) {
          onAnswerCallback(answerPayload);
        } else if (signalSender) {
          signalSender('answer', answerPayload);
        }
      } else if (signalType === 'answer') {
        if (peerConnection.signalingState === 'have-local-offer') {
          stopReadyRetries();
          await peerConnection.setRemoteDescription(new RTCSessionDescription(normalizeSdp(payload)));
          await flushCandidateQueue();
        }
      } else if (signalType === 'candidate') {
        if (!peerConnection.remoteDescription) {
          candidateQueue.push(payload);
        } else {
          await peerConnection.addIceCandidate(new RTCIceCandidate(payload));
        }
      }
    } catch (err) {
      console.error('Error handling WebRTC signal:', err);
    }
  }

  function toggleCam() {
    if (localStream.value) {
      const videoTrack = localStream.value.getVideoTracks()[0];
      if (videoTrack) {
        videoTrack.enabled = !videoTrack.enabled;
        isCamActive.value = videoTrack.enabled;
      }
    }
  }

  function toggleMic() {
    if (localStream.value) {
      const audioTrack = localStream.value.getAudioTracks()[0];
      if (audioTrack) {
        audioTrack.enabled = !audioTrack.enabled;
        isMicActive.value = audioTrack.enabled;
      }
    }
  }

  function toggleMask() {
    isMaskMode.value = !isMaskMode.value;
  }

  function closePeerConnection() {
    stopReadyRetries();
    pendingSignals.length = 0;
    candidateQueue.length = 0;
    remoteTracks.length = 0;
    if (localStream.value) {
      localStream.value.getTracks().forEach((track) => track.stop());
      localStream.value = null;
    }
    if (peerConnection) {
      peerConnection.close();
      peerConnection = null;
    }
    remoteStream.value = null;
    isConnected.value = false;
    isConnecting.value = false;
  }

  return {
    localStream,
    remoteStream,
    isCamActive,
    isMicActive,
    isMaskMode,
    isConnecting,
    isConnected,
    startMedia,
    initPeerConnection,
    handleSignal,
    toggleCam,
    toggleMic,
    toggleMask,
    closePeerConnection,
  };
}

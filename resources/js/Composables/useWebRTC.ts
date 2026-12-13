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
  const connectionFailed = ref(false);
  const unmaskRequestedByMe = ref(false);
  const unmaskRequestedByPeer = ref(false);

  type SignalType = 'ready' | 'offer' | 'answer' | 'candidate' | 'unmask_request' | 'unmask_accept';

  let peerConnection: RTCPeerConnection | null = null;
  let currentRoomId: string | null = null;
  let initiatorRole = false;
  let offerSent = false;
  let readyRetryTimer: ReturnType<typeof setInterval> | null = null;
  let maskDrawTimer: ReturnType<typeof setInterval> | null = null;
  let maskSourceVideo: HTMLVideoElement | null = null;
  let rawVideoTrack: MediaStreamTrack | null = null;
  let maskCanvasStream: MediaStream | null = null;
  let signalSender: ((type: SignalType, payload: any) => void) | null = null;
  const candidateQueue: any[] = [];
  const pendingSignals: Array<{
    signalType: SignalType;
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

  function stopMaskCanvas() {
    if (maskDrawTimer) {
      clearInterval(maskDrawTimer);
      maskDrawTimer = null;
    }
    if (maskSourceVideo) {
      maskSourceVideo.pause();
      maskSourceVideo.srcObject = null;
      maskSourceVideo = null;
    }
    if (maskCanvasStream) {
      maskCanvasStream.getTracks().forEach((t) => t.stop());
      maskCanvasStream = null;
    }
  }

  /**
   * Build a live pixelated retro-mask video stream from a raw camera stream using an offscreen canvas.
   */
  function createMaskedStream(rawStream: MediaStream): MediaStream {
    if (typeof document === 'undefined') {
      isMaskMode.value = false;
      return rawStream;
    }
    const videoTrack = rawStream.getVideoTracks()[0];
    if (!videoTrack) {
      isMaskMode.value = false;
      return rawStream;
    }

    rawVideoTrack = videoTrack;
    const smallCanvas = document.createElement('canvas');
    smallCanvas.width = 40;
    smallCanvas.height = 30;
    const smallCtx = smallCanvas.getContext('2d');

    const outputCanvas = document.createElement('canvas');
    outputCanvas.width = 320;
    outputCanvas.height = 240;
    const outCtx = outputCanvas.getContext('2d');

    if (!smallCtx || !outCtx || typeof outputCanvas.captureStream !== 'function') {
      isMaskMode.value = false;
      return rawStream;
    }

    stopMaskCanvas();
    const sourceVideo = document.createElement('video');
    sourceVideo.srcObject = new MediaStream([videoTrack]);
    sourceVideo.muted = true;
    sourceVideo.playsInline = true;
    sourceVideo.play().catch(() => {});
    maskSourceVideo = sourceVideo;

    maskDrawTimer = setInterval(() => {
      if (sourceVideo.readyState >= 2) {
        smallCtx.drawImage(sourceVideo, 0, 0, smallCanvas.width, smallCanvas.height);
        outCtx.imageSmoothingEnabled = false;
        outCtx.drawImage(smallCanvas, 0, 0, outputCanvas.width, outputCanvas.height);
      }
    }, 42); // ~24fps

    maskCanvasStream = outputCanvas.captureStream(24);
    const combined = new MediaStream();
    maskCanvasStream.getVideoTracks().forEach((t) => {
      t.enabled = isCamActive.value;
      combined.addTrack(t);
    });
    rawStream.getAudioTracks().forEach((t) => combined.addTrack(t));
    return combined;
  }

  async function applyUnmask() {
    if (!isMaskMode.value) return;
    isMaskMode.value = false;
    unmaskRequestedByMe.value = false;
    unmaskRequestedByPeer.value = false;
    stopMaskCanvas();

    if (rawVideoTrack && rawVideoTrack.readyState === 'live') {
      rawVideoTrack.enabled = isCamActive.value;
      const audioTracks = localStream.value ? localStream.value.getAudioTracks() : [];
      localStream.value = new MediaStream([rawVideoTrack, ...audioTracks]);

      if (peerConnection) {
        const videoSender = peerConnection.getSenders().find((s) => s.track?.kind === 'video');
        if (videoSender) {
          try {
            await videoSender.replaceTrack(rawVideoTrack);
          } catch (err) {
            console.warn('Failed to swap to raw video track:', err);
          }
        }
      }
    }
  }

  async function applyMask() {
    if (isMaskMode.value || !localStream.value) return;
    const currentVideo = rawVideoTrack && rawVideoTrack.readyState === 'live'
      ? rawVideoTrack
      : localStream.value.getVideoTracks()[0];
    if (!currentVideo) return;

    isMaskMode.value = true;
    const masked = createMaskedStream(new MediaStream([currentVideo, ...localStream.value.getAudioTracks()]));
    localStream.value = masked;
    const maskedVideoTrack = masked.getVideoTracks()[0];

    if (peerConnection && maskedVideoTrack) {
      const videoSender = peerConnection.getSenders().find((s) => s.track?.kind === 'video');
      if (videoSender) {
        try {
          await videoSender.replaceTrack(maskedVideoTrack);
        } catch (err) {
          console.warn('Failed to swap to masked video track:', err);
        }
      }
    }
  }

  function requestUnmask() {
    unmaskRequestedByMe.value = true;
    if (unmaskRequestedByPeer.value) {
      signalSender?.('unmask_accept', {});
      applyUnmask();
    } else {
      signalSender?.('unmask_request', {});
    }
  }

  function acceptUnmask() {
    if (!unmaskRequestedByPeer.value) return;
    signalSender?.('unmask_accept', {});
    applyUnmask();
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

  async function sendOffer(iceRestart = false) {
    if (!peerConnection || !signalSender) return;
    try {
      const offer = await peerConnection.createOffer({
        offerToReceiveAudio: true,
        offerToReceiveVideo: true,
        iceRestart,
      });
      await peerConnection.setLocalDescription(offer);
      offerSent = true;
      signalSender('offer', { type: offer.type, sdp: offer.sdp });
    } catch (err) {
      console.error('Failed to create/send WebRTC offer:', err);
    }
  }

  async function retryConnection() {
    connectionFailed.value = false;
    isConnecting.value = true;
    if (initiatorRole && peerConnection) {
      await sendOffer(true);
    } else {
      signalSender?.('ready', { initiator: initiatorRole, iceRestart: true });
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
        const rawStream = await navigator.mediaDevices.getUserMedia({
          video: { width: { ideal: 640 }, height: { ideal: 480 }, frameRate: { max: 30 } },
          audio: enableAudio,
        });
        const stream = enableMask ? createMaskedStream(rawStream) : rawStream;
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
    onSignalCallback?: (type: SignalType, payload: any) => void
  ) {
    currentRoomId = roomId;
    initiatorRole = isInitiator;
    offerSent = false;
    connectionFailed.value = false;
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
        connectionFailed.value = false;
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
          connectionFailed.value = false;
          stopReadyRetries();
        } else if (state === 'failed') {
          isConnected.value = false;
          isConnecting.value = false;
          connectionFailed.value = true;
        } else if (state === 'disconnected') {
          isConnected.value = false;
        }
      };

      peerConnection.oniceconnectionstatechange = () => {
        if (peerConnection?.iceConnectionState === 'failed') {
          connectionFailed.value = true;
          isConnecting.value = false;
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
      connectionFailed.value = true;
    }
  }

  /**
   * Process received ready handshake, unmask signals, SDP offer, answer, or ICE candidate from peer.
   */
  async function handleSignal(
    signalType: SignalType,
    payload: any,
    onAnswerCallback?: (answer: RTCSessionDescriptionInit) => void
  ) {
    if (signalType === 'unmask_request') {
      unmaskRequestedByPeer.value = true;
      if (unmaskRequestedByMe.value) {
        signalSender?.('unmask_accept', {});
        await applyUnmask();
      }
      return;
    }

    if (signalType === 'unmask_accept') {
      if (unmaskRequestedByMe.value) {
        await applyUnmask();
      }
      return;
    }

    if (!peerConnection) {
      pendingSignals.push({ signalType, payload, onAnswerCallback });
      return;
    }

    try {
      if (signalType === 'ready') {
        if (initiatorRole && payload?.iceRestart === true) {
          await sendOffer(true);
        } else if (initiatorRole && !peerConnection.remoteDescription && peerConnection.signalingState === 'stable') {
          await sendOffer();
        } else if (!initiatorRole && !peerConnection.remoteDescription && !offerSent && signalSender) {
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
        if (rawVideoTrack) {
          rawVideoTrack.enabled = isCamActive.value;
        }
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
    if (isMaskMode.value) {
      requestUnmask();
    } else {
      applyMask();
    }
  }

  function closePeerConnection() {
    stopReadyRetries();
    stopMaskCanvas();
    pendingSignals.length = 0;
    candidateQueue.length = 0;
    remoteTracks.length = 0;
    if (rawVideoTrack) {
      rawVideoTrack.stop();
      rawVideoTrack = null;
    }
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
    connectionFailed.value = false;
    unmaskRequestedByMe.value = false;
    unmaskRequestedByPeer.value = false;
  }

  return {
    localStream,
    remoteStream,
    isCamActive,
    isMicActive,
    isMaskMode,
    isConnecting,
    isConnected,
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
  };
}

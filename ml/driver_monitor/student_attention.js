// EduSys Classroom Student Attention Monitor
// Powered by driver-monitor FaceLandmarker + EAR/Gaze/HeadPose state machine.
import {
  DEFAULTS,
  DriverState,
  Level,
  AlarmPolicy,
  readFace,
} from "./engine.js";

const CLASSROOM_CFG = {
  ...DEFAULTS,
  microsleep_s: 1.2,
  no_face_s: 2.0,
  no_face_alert_s: 4.5,
  distraction_s: 2.5,
  yaw_limit_deg: 28.0,
  pitch_down_limit_deg: 22.0,
  pitch_up_limit_deg: 25.0,
};

// Map driver-monitor reason strings into classroom-friendly reminders
function toClassroomReason(reason) {
  if (reason.startsWith("Eyes closed")) {
    return {
      key: "eyes",
      level: Level.ALERT,
      title: "WAKE UP! SLEEPING ALARM ACTIVE",
      message: "Eyes closed detected — keep your eyes open for 2 seconds to stop the alarm.",
      voiceText: "Eyes closed detected. Please stay awake and focus on the class.",
      useClip: true,
    };
  }
  if (reason.startsWith("Driver not visible")) {
    return {
      key: "absent",
      level: Level.WARN,
      title: "Eyes / Face Not Visible",
      message: "Please position your face in front of the camera so your eyes are visible.",
      voiceText: "Your face or eyes are not visible. Please look at your camera.",
      useClip: false,
    };
  }
  if (reason.startsWith("Eyes off road")) {
    return {
      key: "away",
      level: Level.ALERT,
      title: "DISTRACTED ALARM ACTIVE!",
      message: "Looking away detected — look back at the class screen for 2 seconds to stop the alarm.",
      voiceText: "You seem distracted. Please focus on your class.",
      useClip: false,
    };
  }
  if (reason.startsWith("Fatigue")) {
    return {
      key: "fatigue",
      level: Level.WARN,
      title: "Fatigue / Drowsiness Detected",
      message: "Frequent eye closure or yawning detected. Stay alert!",
      voiceText: "Fatigue detected. Please stay attentive in class.",
      useClip: true,
    };
  }
  if (reason.startsWith("Yawn")) {
    return {
      key: "yawn",
      level: Level.WARN,
      title: "Yawning Detected",
      message: "Stay fresh and keep focused during the session.",
      voiceText: "Yawning detected. Please stay attentive.",
      useClip: true,
    };
  }
  return null;
}

export class StudentAttentionMonitor {
  constructor(opts) {
    this.video = opts.videoEl;
    this.assetBaseUrl = opts.assetBaseUrl.replace(/\/+$/, "");
    this.onUpdate = opts.onUpdate || (() => {});
    this.onReminder = opts.onReminder || (() => {});
    this.onSync = opts.onSync || (() => {});
    this.isCameraEnabled = opts.isCameraEnabled || (() => true);

    this.state = new DriverState(CLASSROOM_CFG);
    this.alarmPolicy = new AlarmPolicy({
      sirenStartHz: 2.0,
      sirenMaxHz: 6.0,
      sirenRampHz: 0.6,
      sirenHoldS: 2.0,
    });
    this.worker = null;
    this.ready = false;
    this.running = false;
    this.soundEnabled = true;
    this.alarmActive = false;

    this.inFlight = false;
    this.frameId = 0;
    this.lastFrameSentAt = 0;
    this.sampleIntervalMs = 150; // ~6.6 FPS — light CPU/GPU overhead alongside WebRTC
    this.lastT = null;

    // Session metrics
    this.weightedScoreSum = 0;
    this.totalWeight = 0;
    this.liveScore = 100;
    this.sessionScore = 100;
    this.drowsyAlerts = 0;
    this.absentAlerts = 0;
    this.lastAlertType = "";
    this.lastReminderAt = 0;
    this.currentStateLabel = "Initializing...";

    // Voice & alarm siren setup
    this.clips = {};
    this.ac = null;
    this.sirenTimer = 0;
    this.sirenHz = 0;
    this.sirenGain = null;
    this._unlockAudio = () => {
      try {
        const AudioCtx = window.AudioContext || window.webkitAudioContext;
        if (!AudioCtx) return;
        if (!this.ac) this.ac = new AudioCtx();
        if (this.ac.state === "suspended") this.ac.resume().catch(() => {});
      } catch {}
    };
    window.addEventListener("pointerdown", this._unlockAudio, { passive: true });
    window.addEventListener("keydown", this._unlockAudio, { passive: true });
    this._loadVoiceClips();
    this._startWorker();
  }

  _stopSiren() {
    this.sirenHz = 0;
    this.alarmActive = false;
    if (this.sirenTimer) {
      clearTimeout(this.sirenTimer);
      this.sirenTimer = 0;
    }
  }

  _updateSiren(hz) {
    if (!this.soundEnabled || hz <= 0) {
      this._stopSiren();
      return;
    }
    this.alarmActive = true;
    this.sirenHz = hz;
    if (this.sirenTimer) return; // running: next beat picks up updated sirenHz

    try {
      const AudioCtx = window.AudioContext || window.webkitAudioContext;
      if (!AudioCtx) return;
      if (!this.ac) this.ac = new AudioCtx();
      if (this.ac.state === "suspended") this.ac.resume().catch(() => {});
      if (!this.sirenGain) {
        this.sirenGain = this.ac.createGain();
        this.sirenGain.gain.value = 0.45; // Loud clear wake-up alarm
        this.sirenGain.connect(this.ac.destination);
      }
    } catch {
      return;
    }

    // Silence any speech/clip so the wake-up siren owns the audio output
    if ("speechSynthesis" in window) {
      try { window.speechSynthesis.cancel(); } catch {}
    }

    let high = true;
    const beat = () => {
      if (!this.soundEnabled || this.sirenHz <= 0) {
        this._stopSiren();
        return;
      }
      const half = 0.5 / this.sirenHz;
      try {
        const o = this.ac.createOscillator();
        o.type = "square";
        o.frequency.value = high ? 1900 : 1250;
        o.connect(this.sirenGain);
        o.start();
        o.stop(this.ac.currentTime + half * 0.9);
        if (high && navigator.vibrate) {
          try { navigator.vibrate([180, 60, 180]); } catch {}
        }
      } catch {}
      high = !high;
      this.sirenTimer = setTimeout(beat, half * 1000);
    };
    beat();
  }

  _loadVoiceClips() {
    for (const key of ["eyes", "fatigue", "yawn"]) {
      const a = new Audio(`${this.assetBaseUrl}/voice/${key}.mp3`);
      a.preload = "auto";
      this.clips[key] = a;
    }
  }

  _playBeep(urgent = false) {
    if (!this.soundEnabled) return;
    try {
      if (!this.ac) {
        const AudioCtx = window.AudioContext || window.webkitAudioContext;
        if (AudioCtx) this.ac = new AudioCtx();
      }
      if (!this.ac) return;
      if (this.ac.state === "suspended") this.ac.resume().catch(() => {});
      const now = this.ac.currentTime;
      const osc = this.ac.createOscillator();
      const gain = this.ac.createGain();
      osc.type = urgent ? "triangle" : "sine";
      osc.frequency.setValueAtTime(urgent ? 880 : 620, now);
      if (urgent) osc.frequency.setValueAtTime(1040, now + 0.14);
      gain.gain.setValueAtTime(0.001, now);
      gain.gain.exponentialRampToValueAtTime(0.14, now + 0.02);
      gain.gain.exponentialRampToValueAtTime(0.001, now + (urgent ? 0.34 : 0.22));
      osc.connect(gain);
      gain.connect(this.ac.destination);
      osc.start(now);
      osc.stop(now + 0.36);
    } catch {}
  }

  _speakReminder(info) {
    if (!this.soundEnabled) return;
    this._playBeep(info.level === Level.ALERT);
    if (info.useClip && this.clips[info.key]) {
      const a = this.clips[info.key];
      a.currentTime = 0;
      a.play().catch(() => {});
      return;
    }
    if ("speechSynthesis" in window) {
      try {
        window.speechSynthesis.cancel();
        const u = new SpeechSynthesisUtterance(info.voiceText);
        u.rate = 1.0;
        window.speechSynthesis.speak(u);
      } catch {}
    }
  }

  _startWorker() {
    this.worker = new Worker(`${this.assetBaseUrl}/worker.js`);
    this.worker.onmessage = (e) => {
      const msg = e.data;
      if (msg.type === "progress") {
        const pct = msg.total ? Math.round((msg.loaded / msg.total) * 100) : 0;
        this.currentStateLabel = `Loading ${msg.label} (${pct}%)`;
        this.onUpdate(this.getSnapshot());
      } else if (msg.type === "ready") {
        this.ready = true;
        this.currentStateLabel = "Calibrating (2s)...";
        this.onUpdate(this.getSnapshot());
        this.startLoop();
      } else if (msg.type === "result") {
        this.inFlight = false;
        this._handleResult(msg);
      } else if (msg.type === "error") {
        this.inFlight = false;
        this.currentStateLabel = "Face Model Unavailable";
        this.onUpdate(this.getSnapshot());
      }
    };
    this.worker.postMessage({ type: "init", baseUrl: this.assetBaseUrl });
  }

  startLoop() {
    if (this.running) return;
    this.running = true;
    const tick = async (now) => {
      if (!this.running) return;
      if (this.ready && !this.inFlight && now - this.lastFrameSentAt >= this.sampleIntervalMs) {
        if (this.video && this.video.readyState >= 2 && this.video.videoWidth > 0 && this.video.videoHeight > 0 && this.isCameraEnabled()) {
          try {
            this.inFlight = true;
            this.lastFrameSentAt = now;
            const bitmap = await createImageBitmap(this.video);
            this.worker.postMessage(
              { type: "frame", bitmap, ts: now, id: ++this.frameId },
              [bitmap]
            );
          } catch {
            this.inFlight = false;
          }
        } else if (!this.isCameraEnabled()) {
          this._stopSiren();
          this.currentStateLabel = "Camera Off · Paused";
          this.lastAlertType = "";
          this.onReminder(null, this.getSnapshot());
          this.onUpdate(this.getSnapshot());
        }
      }
      requestAnimationFrame(tick);
    };
    requestAnimationFrame(tick);

    this.syncTimer = setInterval(() => {
      if (this.ready && this.totalWeight > 0) {
        this.onSync(this.getSnapshot());
      }
    }, 10000);
  }

  _handleResult(msg) {
    const t = performance.now() / 1000;
    const dt = this.lastT === null ? 0.15 : Math.min(0.5, Math.max(0.05, t - this.lastT));
    this.lastT = t;

    const vw = this.video ? this.video.videoWidth || 640 : 640;
    const vh = this.video ? this.video.videoHeight || 360 : 360;

    let fakeResult = { faceLandmarks: [], faceBlendshapes: [] };
    if (msg.face && msg.face.xyz) {
      const xyz = msg.face.xyz;
      const pts = [];
      for (let i = 0; i < xyz.length; i += 3) {
        pts.push({ x: xyz[i], y: xyz[i + 1], z: xyz[i + 2] });
      }
      fakeResult.faceLandmarks = [pts];
      if (msg.face.shapes) {
        fakeResult.faceBlendshapes = [
          {
            categories: Object.entries(msg.face.shapes).map(([categoryName, score]) => ({
              categoryName,
              score,
            })),
          },
        ];
      }
    }

    const faceReading = readFace(fakeResult, vw, vh);
    const frameInput = faceReading
      ? {
          t,
          face: true,
          ear: faceReading.ear,
          mar: faceReading.mar,
          pitch: faceReading.pitch,
          yaw: faceReading.yaw,
          gaze: faceReading.gaze,
          blink: faceReading.blink,
          jawOpen: faceReading.jawOpen,
          phone: false,
          phoneNearFace: false,
          handAtEar: false,
        }
      : {
          t,
          face: false,
          ear: 0,
          mar: 0,
          pitch: 0,
          yaw: 0,
          gaze: 0,
          blink: null,
          jawOpen: null,
          phone: false,
          phoneNearFace: false,
          handAtEar: false,
        };

    const st = this.state.update(frameInput);

    // Compute instantaneous attention target (0-100)
    let target = 100;
    if (!faceReading) {
      target = st.level === Level.ALERT ? 10 : st.level === Level.WARN ? 45 : 80;
    } else if (st.eyesClosed) {
      target = st.level === Level.ALERT ? 10 : 50;
    } else if (st.level === Level.ALERT) {
      target = 25;
    } else if (st.level === Level.WARN) {
      target = 62;
    } else {
      target = 100;
    }

    this.liveScore = Math.round(this.liveScore * 0.75 + target * 0.25);
    this.weightedScoreSum += target * dt;
    this.totalWeight += dt;
    this.sessionScore = Math.max(0, Math.min(100, Math.round((this.weightedScoreSum / this.totalWeight) * 100) / 100));

    // Determine primary classroom state + trigger alerts/reminders
    let activeReminder = null;
    for (const r of st.reasons) {
      const mapped = toClassroomReason(r);
      if (mapped) {
        activeReminder = mapped;
        break;
      }
    }

    if (st.calibrating) {
      this.currentStateLabel = st.calibrationHint ? `Calibrating: ${st.calibrationHint}` : "Calibrating (2s)...";
    } else if (activeReminder) {
      this.currentStateLabel = activeReminder.title;
    } else {
      this.currentStateLabel = "Focused";
    }

    // Track episode counts when transitioning into Eyes Closed or Not Visible
    const currentKey = activeReminder ? activeReminder.key : "";
    if (currentKey === "eyes" && this.lastAlertType !== "eyes") {
      this.drowsyAlerts++;
    }
    if (currentKey === "absent" && this.lastAlertType !== "absent") {
      this.absentAlerts++;
    }
    this.lastAlertType = currentKey;

    // Wake-up & distraction siren alarm (holds until focused with eyes open for 2.0s)
    const alarmReasons = st.reasons.map((r) => (r.startsWith("Eyes off road") ? "Eyes closed" : r));
    const alarmState = this.alarmPolicy.update(alarmReasons, t, st.level >= Level.ALERT, st.yawns);
    this._updateSiren(alarmState.sirenHz);

    if (activeReminder && (activeReminder.key === "eyes" || activeReminder.key === "away")) {
      this.lastSirenReason = activeReminder;
    } else if (alarmState.sirenHz <= 0) {
      this.lastSirenReason = null;
    }

    if (alarmState.sirenHz <= 0 && alarmState.cue && activeReminder) {
      this._speakReminder(activeReminder);
    }

    if (alarmState.sirenHz > 0) {
      const alarmRem = (activeReminder && (activeReminder.key === "eyes" || activeReminder.key === "away"))
        ? activeReminder
        : (this.lastSirenReason || toClassroomReason("Eyes closed"));
      this.onReminder({ ...alarmRem, alarmActive: true }, this.getSnapshot());
    } else if (st.reasons.length > 0 && activeReminder) {
      this.onReminder({ ...activeReminder, alarmActive: false }, this.getSnapshot());
    } else {
      this.onReminder(null, this.getSnapshot());
    }

    this.onUpdate(this.getSnapshot());
  }

  setSoundEnabled(enabled) {
    this.soundEnabled = !!enabled;
    if (!this.soundEnabled) {
      this._stopSiren();
      if ("speechSynthesis" in window) {
        try { window.speechSynthesis.cancel(); } catch {}
      }
    }
  }

  getSnapshot() {
    return {
      ready: this.ready,
      liveScore: this.liveScore,
      sessionScore: Number(this.sessionScore.toFixed(2)),
      stateLabel: this.currentStateLabel,
      drowsyAlerts: this.drowsyAlerts,
      absentAlerts: this.absentAlerts,
      alarmActive: this.alarmActive,
    };
  }

  stop() {
    this.running = false;
    this._stopSiren();
    window.removeEventListener("pointerdown", this._unlockAudio);
    window.removeEventListener("keydown", this._unlockAudio);
    if (this.syncTimer) clearInterval(this.syncTimer);
    if (this.worker) this.worker.terminate();
  }
}

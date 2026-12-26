(function (global) {
    const STORAGE_KEY = 'quoridor_sound_muted';
    let audioCtx = null;
    let muted = false;

    try {
        muted = global.localStorage.getItem(STORAGE_KEY) === '1';
    } catch {
        muted = false;
    }

    function getContext() {
        if (muted) return null;
        const Ctx = global.AudioContext || global.webkitAudioContext;
        if (!Ctx) return null;
        if (!audioCtx) {
            audioCtx = new Ctx();
        }
        if (audioCtx.state === 'suspended') {
            audioCtx.resume().catch(() => {});
        }
        return audioCtx;
    }

    function playTone(ctx, type, startFreq, endFreq, startTime, duration, peakGain) {
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.type = type;
        osc.frequency.setValueAtTime(startFreq, startTime);
        if (endFreq !== startFreq) {
            osc.frequency.exponentialRampToValueAtTime(Math.max(20, endFreq), startTime + duration);
        }

        gain.gain.setValueAtTime(0.0001, startTime);
        gain.gain.linearRampToValueAtTime(peakGain, startTime + 0.008);
        gain.gain.exponentialRampToValueAtTime(0.0001, startTime + duration);

        osc.connect(gain);
        gain.connect(ctx.destination);
        osc.start(startTime);
        osc.stop(startTime + duration + 0.02);
    }

    function playMove() {
        const ctx = getContext();
        if (!ctx) return;
        const now = ctx.currentTime;
        playTone(ctx, 'triangle', 320, 125, now, 0.075, 0.16);
        playTone(ctx, 'sine', 640, 260, now, 0.035, 0.06);
    }

    function playWall() {
        const ctx = getContext();
        if (!ctx) return;
        const now = ctx.currentTime;
        playTone(ctx, 'triangle', 165, 68, now, 0.11, 0.22);
        playTone(ctx, 'sine', 480, 190, now, 0.05, 0.09);
    }

    function playYourTurn() {
        const ctx = getContext();
        if (!ctx) return;
        const now = ctx.currentTime;
        playTone(ctx, 'sine', 523.25, 523.25, now, 0.14, 0.1);
        playTone(ctx, 'sine', 659.25, 659.25, now + 0.09, 0.18, 0.11);
    }

    function playVictory() {
        const ctx = getContext();
        if (!ctx) return;
        const now = ctx.currentTime;
        const notes = [523.25, 659.25, 783.99, 1046.5];
        notes.forEach(function (freq, idx) {
            playTone(ctx, 'triangle', freq, freq, now + idx * 0.09, 0.26, 0.13);
        });
    }

    function playDefeat() {
        const ctx = getContext();
        if (!ctx) return;
        const now = ctx.currentTime;
        playTone(ctx, 'triangle', 392.0, 369.99, now, 0.2, 0.11);
        playTone(ctx, 'triangle', 329.63, 293.66, now + 0.16, 0.28, 0.11);
    }

    function isMuted() {
        return muted;
    }

    function setMuted(nextMuted) {
        muted = Boolean(nextMuted);
        try {
            global.localStorage.setItem(STORAGE_KEY, muted ? '1' : '0');
        } catch {
        }
        return muted;
    }

    function toggleMute() {
        const next = setMuted(!muted);
        if (!next) {
            playMove();
        }
        return next;
    }

    global.QuoridorSound = {
        playMove,
        playWall,
        playYourTurn,
        playVictory,
        playDefeat,
        isMuted,
        setMuted,
        toggleMute
    };
})(window);

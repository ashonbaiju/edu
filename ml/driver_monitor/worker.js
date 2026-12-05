// Face Landmarker Web Worker for EduSys Live Class Attention Monitor
// Adapted from driver-monitor (https://github.com/iice257/driver-monitor.git)
// Runs @mediapipe/tasks-vision 0.10.14 self-hosted (no CDN required at runtime).

const VERSION = "0.10.14";
const GPU_TIMEOUT_MS = 4000;

let FaceLandmarker = null;
let FilesetResolver = null;
let face = null;
let basePath = "";
let delegateUsed = "GPU";

async function fetchBytes(url, key, label, approxBytes) {
  const res = await fetch(url);
  if (!res.ok) throw new Error(`${label}: ${url} returned ${res.status}`);
  if (!res.body) {
    const buf = new Uint8Array(await res.arrayBuffer());
    postMessage({ type: "progress", key, label, loaded: buf.byteLength, total: buf.byteLength });
    return buf;
  }
  const parts = [];
  let loaded = 0;
  let last = 0;
  const total = Number(res.headers.get("Content-Length")) || approxBytes;
  const reader = res.body.getReader();
  for (;;) {
    const { done, value } = await reader.read();
    if (done) break;
    parts.push(value);
    loaded += value.length;
    const now = performance.now();
    if (now - last > 80) {
      last = now;
      postMessage({ type: "progress", key, label, loaded: Math.min(loaded, total), total });
    }
  }
  postMessage({ type: "progress", key, label, loaded: total, total });
  const out = new Uint8Array(loaded);
  let at = 0;
  for (const p of parts) {
    out.set(p, at);
    at += p.length;
  }
  return out;
}

const simd = () =>
  WebAssembly.validate(
    new Uint8Array([0, 97, 115, 109, 1, 0, 0, 0, 1, 5, 1, 96, 0, 1, 123, 3, 2, 1, 0, 10, 10, 1, 8, 0, 65, 0, 253, 15, 253, 98, 11])
  );

const withTimeout = (p, ms, what) =>
  Promise.race([p, new Promise((_, rej) => setTimeout(() => rej(new Error(`${what} took > ${ms / 1000}s`)), ms))]);

async function loadRuntime(vendorDir) {
  const src = new TextDecoder().decode(
    await fetchBytes(`${vendorDir}/vision_bundle.cjs`, "bundle", "Face Runtime", 137025)
  );
  const mod = { exports: {} };
  new Function("module", "exports", src)(mod, mod.exports);
  ({ FaceLandmarker, FilesetResolver } = mod.exports);

  const wasmFile = simd() ? "vision_wasm_internal.wasm" : "vision_wasm_nosimd_internal.wasm";
  const wasmSize = simd() ? 9423986 : 9294247;
  await fetchBytes(`${vendorDir}/wasm/${wasmFile}`, "wasm", "Vision WASM", wasmSize);
  return FilesetResolver.forVisionTasks(`${vendorDir}/wasm`);
}

async function createLandmarker(build, warm) {
  const blank = new OffscreenCanvas(320, 240);
  blank.getContext("2d").fillRect(0, 0, 320, 240);
  const attempt = async (delegate) => {
    const task = await build(delegate);
    warm(task, blank);
    return task;
  };
  try {
    const task = await withTimeout(attempt("GPU"), GPU_TIMEOUT_MS, "GPU init");
    delegateUsed = "GPU";
    return task;
  } catch (err) {
    delegateUsed = "CPU";
    return attempt("CPU");
  }
}

async function init(cfgBaseUrl) {
  basePath = (cfgBaseUrl || "").replace(/\/+$/, "");
  const vendorDir = `${basePath}/vendor/tasks-vision-${VERSION}`;
  const modelUrl = `${basePath}/models/face_landmarker.task`;

  const modelPromise = fetchBytes(modelUrl, "face", "Face Landmark Model", 3758596);
  const fileset = await loadRuntime(vendorDir);
  const modelBytes = await modelPromise;

  face = await createLandmarker(
    (delegate) =>
      FaceLandmarker.createFromOptions(fileset, {
        baseOptions: { modelAssetBuffer: modelBytes, delegate },
        runningMode: "VIDEO",
        numFaces: 1,
        outputFaceBlendshapes: true,
      }),
    (task, blank) => task.detectForVideo(blank, 1)
  );
  postMessage({ type: "ready", delegate: delegateUsed });
}

function analyse({ bitmap, ts, id }) {
  const t0 = performance.now();
  const fr = face ? face.detectForVideo(bitmap, ts) : {};
  const t1 = performance.now();
  let found = null;
  if (fr.faceLandmarks && fr.faceLandmarks.length) {
    const lm = fr.faceLandmarks[0];
    const xyz = new Float32Array(lm.length * 3);
    for (let i = 0; i < lm.length; i++) {
      xyz[i * 3] = lm[i].x;
      xyz[i * 3 + 1] = lm[i].y;
      xyz[i * 3 + 2] = lm[i].z;
    }
    const shapes = {};
    const cats = (fr.faceBlendshapes && fr.faceBlendshapes[0] && fr.faceBlendshapes[0].categories) || [];
    for (const c of cats) {
      if (c.categoryName === "eyeBlinkLeft" || c.categoryName === "eyeBlinkRight" || c.categoryName === "jawOpen") {
        shapes[c.categoryName] = c.score;
      }
    }
    found = { xyz, shapes };
  }
  const bw = bitmap.width;
  bitmap.close();
  postMessage(
    { type: "result", id, face: found, bw, ms: t1 - t0 },
    found ? [found.xyz.buffer] : []
  );
}

self.onmessage = (e) => {
  const d = e.data;
  if (d.type === "init") {
    init(d.baseUrl).catch((err) => postMessage({ type: "error", message: String((err && err.message) || err) }));
  } else if (d.type === "frame") {
    try {
      analyse(d);
    } catch (err) {
      if (d.bitmap) try { d.bitmap.close(); } catch {}
      postMessage({ type: "error", message: String((err && err.message) || err) });
    }
  }
};

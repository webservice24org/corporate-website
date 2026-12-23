import { Dialog, DialogPanel, DialogTitle } from "@headlessui/react";
import { router } from "@inertiajs/react";
import axios from "axios";
import { Camera, MapPin, ShieldCheck, RefreshCw, X } from "lucide-react";
import { useEffect, useRef, useState } from "react";
import { captureDimensions, validatePosition } from "./evidence-capture";
import WorkListEditor from "./WorkListEditor";
import { type WorkDraft, serializeWork, workCounts, workDraftError } from "./work-list";

export type PunchIntent = { direction: "check_in" | "check_out"; attendance_date: string; shift_id: number };
type Capture = {
    file: File; latitude: number; longitude: number; accuracy_m: number;
    token: string; expiresAt: number;
};
type Props = {
    intent: PunchIntent;
    maxAccuracy: number;
    maxBytes: number;
    maxWorkItems: number;
    maxWorkDescription: number;
    onClose: () => void;
    onSaved: () => void;
};

function position(): Promise<GeolocationPosition> {
    return new Promise((resolve, reject) => navigator.geolocation.getCurrentPosition(resolve, reject, {
        enableHighAccuracy: true, maximumAge: 0, timeout: 25000,
    }));
}

function jpeg(canvas: HTMLCanvasElement, quality: number): Promise<Blob> {
    return new Promise((resolve, reject) => canvas.toBlob(
        blob => blob ? resolve(blob) : reject(new Error("Could not capture a camera frame.")),
        "image/jpeg", quality,
    ));
}

async function snapshot(video: HTMLVideoElement, maxBytes: number): Promise<File> {
    if (video.readyState < 2 || video.videoWidth < 160 || video.videoHeight < 160) {
        throw new Error("Camera is not ready. Wait for the live preview.");
    }
    const canvas = document.createElement("canvas");
    const initial = captureDimensions(video.videoWidth, video.videoHeight, 640);
    if (initial.width < 160 || initial.height < 160) throw new Error("Camera frame is too narrow. Use a regular front camera.");
    canvas.width = initial.width;
    canvas.height = initial.height;
    const context = canvas.getContext("2d");
    if (!context) throw new Error("Camera capture is unavailable.");
    context.drawImage(video, 0, 0, canvas.width, canvas.height);
    const reduced = document.createElement("canvas");
    try {
        // Reuse one captured frame; never grab a second frame while compressing.
        for (const edge of [640, 480, 320]) {
            const dimensions = captureDimensions(initial.width, initial.height, edge);
            let target = canvas;
            if (dimensions.width !== initial.width || dimensions.height !== initial.height) {
                // Keep the backend's minimum useful image dimensions.
                if (dimensions.width < 160 || dimensions.height < 160) continue;
                reduced.width = dimensions.width; reduced.height = dimensions.height;
                const ctx = reduced.getContext("2d");
                if (!ctx) continue;
                ctx.drawImage(canvas, 0, 0, reduced.width, reduced.height);
                target = reduced;
            }
            for (const quality of [0.82, 0.72, 0.62, 0.52, 0.42]) {
                const blob = await jpeg(target, quality);
                if (blob.type === "image/jpeg" && blob.size <= maxBytes) {
                    return new File([blob], "selfie.jpg", { type: "image/jpeg" });
                }
            }
        }
        throw new Error("The photo is too large. Retake the selfie in good light.");
    } finally {
        canvas.width = 0; canvas.height = 0;
        reduced.width = 0; reduced.height = 0;
    }
}

function message(error: unknown): string {
    if (axios.isAxiosError(error)) {
        const errors = error.response?.data?.errors;
        if (errors && typeof errors === "object") {
            const first = Object.values(errors).flat()[0];
            if (typeof first === "string") return first;
        }
        return error.response?.status === 403 ? "Your self attendance access is disabled." :
            error.response?.status === 429 ? "Too many attempts. Wait a minute and try again." :
            typeof error.response?.data?.message === "string" ? error.response.data.message : "Could not connect to the attendance server.";
    }
    if (error && typeof error === "object" && "code" in error) {
        if (error.code === 1) return "Location permission was denied. Allow location access and retry.";
        if (error.code === 2) return "Location is unavailable. Turn on device location services and retry.";
        if (error.code === 3) return "Location request timed out. Move to a place with a better signal and retry.";
    }
    if (error instanceof DOMException) {
        if (error.name === "NotAllowedError") return "Camera permission was denied. Allow camera access in your browser.";
        if (error.name === "NotFoundError") return "No camera found. Try on a device with a front camera.";
        if (error.name === "NotReadableError") return "Camera is busy or unavailable. Close other camera apps.";
    }
    return error instanceof Error ? error.message : "Capture failed. Please try again.";
}

export default function SelfAttendanceCapture({ intent, maxAccuracy, maxBytes, maxWorkItems, maxWorkDescription, onClose, onSaved }: Props) {
    const video = useRef<HTMLVideoElement>(null);
    const stream = useRef<MediaStream | null>(null);
    const alive = useRef(true);
    const generation = useRef(0);
    const inFlight = useRef(false);
    const request = useRef<AbortController | null>(null);
    const [ready, setReady] = useState(false);
    const [busy, setBusy] = useState<"camera" | "capture" | "submit" | null>(null);
    const [error, setError] = useState("");
    const [capture, setCapture] = useState<Capture | null>(null);
    const [preview, setPreview] = useState("");
    const [remaining, setRemaining] = useState(0);
    const checkout = intent.direction === "check_out";
    const [step, setStep] = useState<"work" | "capture">(checkout ? "work" : "capture");
    const [workItems, setWorkItems] = useState<WorkDraft[]>([{key: 1, description: "", status: ""}]);
    const counts = workCounts(workItems);

    function continueToCapture() {
        const invalid = workDraftError(workItems, maxWorkItems, maxWorkDescription);
        if (invalid) { setError(invalid); return; }
        setError(""); setStep("capture");
    }

    function editWork() {
        if (inFlight.current) return;
        generation.current++;
        request.current?.abort();
        stopCamera();
        setCapture(null); setReady(false); setRemaining(0); setError(""); setStep("work");
    }


    function stopCamera() {
        stream.current?.getTracks().forEach(track => track.stop());
        stream.current = null;
        if (video.current) video.current.srcObject = null;
    }

    useEffect(() => {
        alive.current = true;
        return () => {
            alive.current = false;
            generation.current++;
            request.current?.abort();
            stopCamera();
        };
    }, []);

    useEffect(() => {
        if (!capture) { setPreview(""); return; }
        const url = URL.createObjectURL(capture.file);
        setPreview(url);
        const tick = () => setRemaining(Math.max(0, Math.ceil((capture.expiresAt - performance.now()) / 1000)));
        tick();
        const timer = window.setInterval(tick, 500);
        return () => { URL.revokeObjectURL(url); window.clearInterval(timer); };
    }, [capture]);

    // No background camera/position monitoring. If the tab is hidden, stop the
    // camera and invalidate any unfinished preview/capture (unless uploading).
    useEffect(() => {
        const onVisibility = () => {
            if (document.visibilityState !== "hidden" || busy === "submit" || step === "work") return;
            generation.current++;
            request.current?.abort();
            stopCamera();
            inFlight.current = false;
            setBusy(null); setCapture(null); setReady(false);
            setError("Capture paused while the page was hidden. Start a fresh capture.");
        };
        document.addEventListener("visibilitychange", onVisibility);
        return () => document.removeEventListener("visibilitychange", onVisibility);
    }, [busy, step]);

    async function startCamera() {
        if (inFlight.current) return;
        setError(""); setCapture(null); setReady(false); stopCamera();
        if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia || !navigator.geolocation) {
            setError("Camera and location require a supported browser on HTTPS (or localhost on this device).");
            return;
        }
        const id = ++generation.current;
        inFlight.current = true; setBusy("camera");
        try {
            const media = await navigator.mediaDevices.getUserMedia({
                audio: false,
                video: { facingMode: { ideal: "user" }, width: { ideal: 640 }, height: { ideal: 640 } },
            });
            if (!alive.current || generation.current !== id || document.visibilityState !== "visible") {
                media.getTracks().forEach(track => track.stop()); return;
            }
            stream.current = media;
            if (!video.current) { stopCamera(); throw new Error("Camera preview could not be opened."); }
            video.current.srcObject = media;
            await video.current.play();
            if (alive.current && generation.current === id) setReady(true);
        } catch (e) {
            if (alive.current && generation.current === id) { stopCamera(); setError(message(e)); }
        } finally {
            if (alive.current && generation.current === id) { inFlight.current = false; setBusy(null); }
        }
    }

    async function captureNow() {
        if (inFlight.current || !video.current || !stream.current || !ready) return;
        const id = ++generation.current;
        const controller = new AbortController();
        request.current = controller;
        inFlight.current = true; setBusy("capture"); setError("");
        try {
            const started = performance.now();
            const { data } = await axios.post<{ capture_token: string; expires_in: number }>(
                "/employee/attendance/capture-challenge", intent, { headers: { Accept: "application/json" }, signal: controller.signal },
            );
            if (!alive.current || generation.current !== id) return;
            const expiresAt = started + data.expires_in * 1000;
            const gps = await position();
            if (!alive.current || generation.current !== id || !video.current || document.visibilityState !== "visible") return;
            const coordinates = validatePosition(gps.coords, gps.timestamp, maxAccuracy, Date.now());
            const file = await snapshot(video.current, maxBytes);
            if (!alive.current || generation.current !== id || document.visibilityState !== "visible") return;
            if (performance.now() >= expiresAt) throw new Error("Capture session expired. Try again.");
            setCapture({file, ...coordinates, token: data.capture_token, expiresAt});
            stopCamera(); setReady(false);
        } catch (e) {
            if (alive.current && generation.current === id) setError(message(e));
        } finally {
            if (alive.current && generation.current === id) { inFlight.current = false; setBusy(null); }
        }
    }

    function submit() {
        if (!capture || inFlight.current || performance.now() >= capture.expiresAt) return;
        // Preserve the draft, but never submit a checkout without valid entries.
        let workPayload = {};
        if (checkout) {
            try {
                workPayload = { work_items: serializeWork(workItems, maxWorkItems, maxWorkDescription) };
            } catch (e) {
                editWork(); setError(message(e)); return;
            }
        }
        inFlight.current = true; setBusy("submit"); setError("");
        router.post("/employee/attendance/punch", {
            ...intent, ...workPayload, capture_token: capture.token, latitude: capture.latitude,
            longitude: capture.longitude, accuracy_m: capture.accuracy_m, selfie: capture.file,
        }, {
            forceFormData: true, preserveScroll: true,
            onSuccess: () => { if (alive.current) onSaved(); },
            onError: errors => {
                if (!alive.current) return;
                setCapture(null); setReady(false);
                if (checkout && Object.keys(errors).some(key => key.startsWith("work_items"))) setStep("work");
                setError(Object.values(errors).join(" ") || "Punch was not saved. Capture again.");
            },
            onFinish: () => { if (alive.current) { inFlight.current = false; setBusy(null); } },
        });
    }

    const close = () => {
        if (busy === "submit") return;
        if (checkout && workItems.some(item => item.description.trim() || item.status) && !window.confirm("Close checkout and discard the unsaved work list?")) return;
        generation.current++; request.current?.abort(); stopCamera(); onClose();
    };
    return (
        <Dialog open={true} onClose={close} className="relative z-50">
            <div className="fixed inset-0 bg-slate-950/70" aria-hidden="true" />
            <div className="fixed inset-0 overflow-y-auto p-3 sm:p-6">
                <div className="flex min-h-full items-center justify-center">
                    <DialogPanel className="w-full max-w-lg overflow-hidden rounded-2xl bg-white shadow-xl">
                        <div className="flex items-center justify-between gap-3 border-b border-slate-200 px-5 py-4">
                            <div><DialogTitle className="text-lg font-semibold">{intent.direction === "check_in" ? "Check in" : "Check out"} · Self attendance</DialogTitle><p className="text-sm text-slate-500">{intent.attendance_date}</p></div>
                            <button type="button" disabled={busy === "submit"} onClick={close} className="rounded-lg p-2 text-slate-500 hover:bg-slate-100 disabled:opacity-40" aria-label="Close capture"><X size={20}/></button>
                        </div>
                        <div className="space-y-4 p-5">
                            {checkout && <div className="flex items-center gap-2 text-xs font-semibold">
                                <span className={`flex-1 rounded-lg px-3 py-2 ${step === "work" ? "bg-indigo-600 text-white" : "bg-emerald-50 text-emerald-800"}`}>1. Daily work list</span>
                                <span className={`flex-1 rounded-lg px-3 py-2 ${step === "capture" ? "bg-indigo-600 text-white" : "bg-slate-100 text-slate-500"}`}>2. Selfie &amp; GPS</span>
                            </div>}
                            {step === "work" ? <>
                                {error && <p role="alert" className="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700">{error}</p>}
                                <WorkListEditor items={workItems} setItems={setWorkItems} maxItems={maxWorkItems} maxDescription={maxWorkDescription} onContinue={continueToCapture}/>
                            </> : <>
                            {checkout && <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm"><span className="font-medium text-slate-700">{counts.total} tasks · {counts.completed} completed · {counts.pending} pending</span><button type="button" onClick={editWork} disabled={!!busy} className="font-semibold text-indigo-700 hover:underline disabled:opacity-40">Edit work list</button></div>}
                            <p className="flex items-start gap-2 text-sm text-slate-600"><ShieldCheck className="mt-0.5 shrink-0 text-indigo-600" size={18}/> Capture one photo and your current location for this punch. Only authorized viewers can access the evidence. No background tracking.</p>
                            <div className="relative mx-auto aspect-square w-full max-w-[320px] overflow-hidden rounded-xl bg-slate-950">
                                <video ref={video} muted playsInline autoPlay className={`h-full w-full object-contain -scale-x-100 ${capture ? "hidden" : ""}`}/>
                                {!ready && !capture && <div className="absolute inset-0 flex flex-col items-center justify-center gap-3 text-slate-300"><Camera size={42}/><p className="text-sm">{busy === "camera" ? "Waiting for camera permission…" : "Camera is off"}</p></div>}
                                {capture && preview && <img src={preview} alt="Captured attendance selfie" className="h-full w-full object-contain"/>}
                            </div>
                            {capture ? (
                                <div className="space-y-2 rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-900">
                                    <div className="flex items-center gap-2 font-semibold"><MapPin size={18}/> Location captured</div>
                                    <p className="font-mono text-xs">{capture.latitude.toFixed(6)}, {capture.longitude.toFixed(6)}</p>
                                    <p>Reported accuracy ±{Math.round(capture.accuracy_m)} m · Photo {(capture.file.size / 1024).toFixed(1)} KiB</p>
                                    <p>{remaining > 0 ? `Submit within ${remaining} seconds.` : "Capture expired. Retake both selfie and location."}</p>
                                </div>
                            ) : <p className="text-center text-xs text-slate-500">Face the camera in good light. Allow camera and location permissions when requested.</p>}
                            {error && <p className="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700" role="alert">{error}</p>}
                            {busy === "capture" && <p className="text-center text-sm text-indigo-700" role="status">Getting current location and compressing photo…</p>}
                            <div className="grid gap-2 sm:grid-cols-2">
                                {capture ? <>
                                    <button type="button" onClick={startCamera} disabled={!!busy} className="flex items-center justify-center gap-2 rounded-xl border px-4 py-3 text-sm font-semibold disabled:opacity-40"><RefreshCw size={18}/> Retake</button>
                                    <button type="button" onClick={submit} disabled={!!busy || remaining <= 0} className="rounded-xl bg-indigo-600 px-4 py-3 text-sm font-semibold text-white disabled:opacity-40">{busy === "submit" ? "Saving…" : checkout ? "Confirm checkout" : "Confirm attendance"}</button>
                                </> : <>
                                    <button type="button" disabled={!!busy || ready} onClick={startCamera} className="rounded-xl border px-4 py-3 text-sm font-semibold disabled:opacity-40">Start camera</button>
                                    <button type="button" disabled={!!busy || !ready} onClick={captureNow} className="flex items-center justify-center gap-2 rounded-xl bg-indigo-600 px-4 py-3 text-sm font-semibold text-white disabled:opacity-40"><Camera size={18}/> Capture selfie &amp; GPS</button>
                                </>}
                            </div>
                            </>}
                        </div>
                    </DialogPanel>
                </div>
            </div>
        </Dialog>
    );
}

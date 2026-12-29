// FlexDots style: reactive dot field hero background, kept very light —
// small canvas, slow drift, dots glow slightly near the pointer.
// Pauses off-screen and under prefers-reduced-motion (static dots).
import { useEffect, useRef } from "react";

export function DotField({ className }: { className?: string }) {
  const ref = useRef<HTMLCanvasElement>(null);
  useEffect(() => {
    const canvas = ref.current;
    if (!canvas) return;
    const ctx = canvas.getContext("2d");
    if (!ctx) return;
    const reduce = matchMedia("(prefers-reduced-motion: reduce)").matches;
    let w = 0, h = 0, raf = 0, running = false, t = 0;
    let mx = -999, my = -999;
    const GAP = 24;
    const resize = () => {
      const r = canvas.parentElement?.getBoundingClientRect();
      w = canvas.width = Math.min(1200, Math.floor(r?.width || 800));
      h = canvas.height = Math.floor(r?.height || 320);
    };
    const draw = () => {
      ctx.clearRect(0, 0, w, h);
      for (let gx = GAP / 2; gx < w; gx += GAP) {
        for (let gy = GAP / 2; gy < h; gy += GAP) {
          const wave = reduce ? 0 : Math.sin(t / 1500 + gx / 110 + gy / 150) * 3.2 + Math.cos(t / 2300 + gx / 220) * 1.4;
          const dx = gx - mx, dy = gy - my;
          const d2 = dx * dx + dy * dy;
          const near = d2 < 120 * 120 ? 1 - Math.sqrt(d2) / 120 : 0;
          ctx.beginPath();
          const pulse = reduce ? 0 : (Math.sin(t / 1100 + gx / 90 + gy / 130) + 1) / 2;
          ctx.arc(gx, gy + wave, 1.05 + pulse * 0.75 + near * 1.7, 0, Math.PI * 2);
          ctx.fillStyle = near > 0.05
            ? `rgba(96,165,250,${0.3 + near * 0.55})`
            : `rgba(160,190,255,${0.10 + pulse * 0.16})`;
          ctx.fill();
        }
      }
    };
    let last = 0; const loop = (now: number) => { if (now - last >= 33) { t += now - last; last = now; draw(); } raf = requestAnimationFrame(loop); };
    const start = () => { if (!running && !reduce) { running = true; raf = requestAnimationFrame(loop); } };
    const stop = () => { running = false; cancelAnimationFrame(raf); };
    resize(); draw();
    const io = new IntersectionObserver(([e]) => (e.isIntersecting ? start() : stop()), { threshold: 0.05 });
    io.observe(canvas);
    const onMove = (e: PointerEvent) => {
      const r = canvas.getBoundingClientRect();
      mx = (e.clientX - r.left) * (w / r.width);
      my = (e.clientY - r.top) * (h / r.height);
      if (reduce) draw();
    };
    const onLeave = () => { mx = my = -999; if (reduce) draw(); };
    canvas.parentElement?.addEventListener("pointermove", onMove);
    canvas.parentElement?.addEventListener("pointerleave", onLeave);
    addEventListener("resize", resize);
    return () => { stop(); io.disconnect(); removeEventListener("resize", resize); };
  }, []);
  return <canvas ref={ref} className={className} aria-hidden="true" />;
}

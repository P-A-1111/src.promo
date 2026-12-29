// Kokonut UI style: Magnet Button — subtle magnetic pull toward the
// pointer, spring back on leave. Disabled on touch / reduced motion.
// Plain CSS transform so the Motion runtime stays out of the bundle.
import { useRef, type ReactNode } from "react";

export function MagnetButton({ children, href, className }: { children: ReactNode; href: string; className?: string }) {
  const ref = useRef<HTMLAnchorElement>(null);
  const reduce = typeof matchMedia !== "undefined" && matchMedia("(prefers-reduced-motion: reduce)").matches;
  return (
    <a
      ref={ref}
      href={href}
      className={className}
      style={reduce ? undefined : { transition: "transform .18s ease-out", willChange: "transform" }}
      onMouseMove={(e) => {
        if (reduce || !ref.current) return;
        const r = ref.current.getBoundingClientRect();
        const x = (e.clientX - r.left - r.width / 2) * 0.18;
        const y = (e.clientY - r.top - r.height / 2) * 0.28;
        ref.current.style.transform = `translate(${x}px, ${y}px)`;
      }}
      onMouseLeave={() => { if (ref.current) ref.current.style.transform = ""; }}
    >
      {children}
    </a>
  );
}

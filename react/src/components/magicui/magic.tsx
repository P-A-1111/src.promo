// Magic UI components (MIT, magicui.design registry), adapted to the
// src.promo stack: Vite + React + Tailwind CSS v4 + Motion. Same APIs
// and effects as the registry originals, restyled only through the
// existing deals.css classes so the site design base does not change.
// No new dependency: cn = clsx + tailwind-merge (already in the app),
// icons come from the site icon set, reduced-motion is respected.
import React, { memo, useCallback, useEffect, useId, useMemo, useRef, useState } from "react";
import { clsx, type ClassValue } from "clsx";
import { twMerge } from "tailwind-merge";
import {
  AnimatePresence, motion, useInView, useMotionTemplate, useMotionValue,
  useReducedMotion, useSpring, useTransform, type MotionValue,
} from "motion/react";

export const cn = (...inputs: ClassValue[]) => twMerge(clsx(inputs));

/* ---------------- Aurora Text ---------------- */
export const AuroraText = memo(({ children, className = "", colors = ["#38bdf8", "#818cf8", "#e879f9", "#34d399"], speed = 0.6 }: {
  children: React.ReactNode; className?: string; colors?: string[]; speed?: number;
}) => (
  <span className={cn("relative inline-block", className)}>
    <span className="sr-only">{children}</span>
    <span aria-hidden="true" className="magic-aurora-text"
      style={{ backgroundImage: `linear-gradient(135deg, ${colors.join(", ")}, ${colors[0]})`, animationDuration: `${10 / speed}s` }}>
      {children}
    </span>
  </span>
));
AuroraText.displayName = "AuroraText";

/* ---------------- Animated Gradient Text ---------------- */
export function AnimatedGradientText({ children, className = "", speed = 1 }: {
  children: React.ReactNode; className?: string; speed?: number;
}) {
  return (
    <span className={cn("magic-gradient-text", className)}
      style={{ animationDuration: `${8 / speed}s` }}>{children}</span>
  );
}

/* ---------------- Backlight ---------------- */
// Glow behind media/search: blurred, saturated copy of the poster (or a
// soft accent gradient when there is no poster), exactly the registry
// poster's mode; the SVG-filter mode is kept for a single media child.
export function Backlight({ children, className, blur = 28, poster, glow = false }: {
  children?: React.ReactNode; className?: string; blur?: number; poster?: string; glow?: boolean;
}) {
  const id = useId().replace(/[^a-zA-Z0-9]/g, "");
  if (glow && !poster) {
    return (
      <div className={cn("magic-backlight", className)}>
        <div aria-hidden="true" className="magic-backlight-glow magic-backlight-gradient"
          style={{ filter: `blur(${blur}px) saturate(1.6)` }} />
        <div className="magic-backlight-body">{children}</div>
      </div>
    );
  }
  if (poster) {
    return (
      <div className={cn("magic-backlight", className)}>
        <div aria-hidden="true" className="magic-backlight-glow"
          style={{ backgroundImage: `url(${JSON.stringify(poster)})`, filter: `blur(${blur}px) saturate(1.8)` }} />
        <div className="magic-backlight-body">{children}</div>
      </div>
    );
  }
  return (
    <div className={cn("magic-backlight", className)}>
      <svg width="0" height="0" aria-hidden="true">
        <filter id={id} x="-50%" y="-50%" width="200%" height="200%" colorInterpolationFilters="sRGB">
          <feGaussianBlur stdDeviation={blur} />
          <feColorMatrix type="saturate" values="1.5" result="glow" />
          <feComposite in="SourceGraphic" in2="glow" operator="over" />
        </filter>
      </svg>
      <div className="magic-backlight-body" style={{ filter: `url(#${id})` }}>{children}</div>
    </div>
  );
}

/* ---------------- Blur Fade ---------------- */
export function BlurFade({ children, className, duration = 0.45, delay = 0, offset = 8, inView = true, blur = "6px" }: {
  children: React.ReactNode; className?: string; duration?: number; delay?: number;
  offset?: number; inView?: boolean; blur?: string;
}) {
  const ref = useRef<HTMLDivElement>(null);
  const reduce = useReducedMotion();
  const inViewResult = useInView(ref, { once: true, margin: "-40px" });
  const show = reduce || !inView || inViewResult;
  return (
    <motion.div ref={ref} className={className}
      initial={reduce ? false : { y: offset, opacity: 0, filter: `blur(${blur})` }}
      animate={show ? { y: 0, opacity: 1, filter: "blur(0px)" } : undefined}
      transition={{ delay: 0.04 + delay, duration, ease: "easeOut" }}>
      {children}
    </motion.div>
  );
}

/* ---------------- Text Animate ---------------- */
export const TextAnimate = memo(({ children, className, as: Tag = "span", delay = 0, duration = 0.5 }: {
  children: string; className?: string; as?: "span" | "h1" | "h2" | "p";
  delay?: number; duration?: number;
}) => {
  const reduce = useReducedMotion();
  const segments = children.split(/(\s+)/);
  const Comp = (motion as any)[Tag] as typeof motion.span;
  if (reduce) return React.createElement(Tag, { className }, children);
  return (
    <Comp className={className} aria-label={children}
      initial="hidden" whileInView="show" viewport={{ once: true, margin: "-40px" }}
      variants={{ hidden: { opacity: 1 }, show: { opacity: 1, transition: { delayChildren: delay, staggerChildren: duration / Math.max(1, segments.length) } } }}>
      <span className="sr-only">{children}</span>
      {segments.map((segment, i) => (
        <motion.span key={`${segment}-${i}`} aria-hidden="true" className="inline-block whitespace-pre"
          variants={{
            hidden: { opacity: 0, filter: "blur(8px)", y: 10 },
            show: { opacity: 1, filter: "blur(0px)", y: 0, transition: { duration: 0.35, ease: "easeOut" } },
          }}>
          {segment}
        </motion.span>
      ))}
    </Comp>
  );
});
TextAnimate.displayName = "TextAnimate";

/* ---------------- Marquee ---------------- */
export function Marquee({ children, className, trackClassName, reverse = false, pauseOnHover = true, repeat = 2, duration = 72, ...props }: {
  children: React.ReactNode; className?: string; trackClassName?: string;
  reverse?: boolean; pauseOnHover?: boolean; repeat?: number; duration?: number;
} & React.HTMLAttributes<HTMLDivElement>) {
  return (
    <div {...props} className={cn("magic-marquee", pauseOnHover && "magic-marquee-pause", className)}
      style={{ ["--magic-marquee-duration" as any]: `${duration}s` }}>
      {Array.from({ length: Math.max(1, repeat) }, (_, i) => (
        <div key={i} aria-hidden={i > 0 || undefined}
          className={cn("magic-marquee-track", reverse && "magic-marquee-reverse", trackClassName)}>
          {children}
        </div>
      ))}
    </div>
  );
}

/* ---------------- Dock ---------------- */
// Magnification adapted to the existing top nav: items scale in place
// (transform only, no layout shift), desktop pointer only.
export function Dock({ children, className, iconMagnification = 1.12, iconDistance = 110 }: {
  children: React.ReactNode; className?: string; iconMagnification?: number; iconDistance?: number;
}) {
  const mouseX = useMotionValue(Infinity);
  const reduce = useReducedMotion();
  return (
    <motion.div className={className}
      onMouseMove={(e) => { if (!reduce) mouseX.set(e.pageX); }}
      onMouseLeave={() => mouseX.set(Infinity)}>
      {React.Children.map(children, (child) =>
        React.isValidElement(child) && (child.type as any) === DockIcon
          ? React.cloneElement(child as React.ReactElement<any>, { mouseX, magnification: iconMagnification, distance: iconDistance, disableMagnification: !!reduce })
          : child)}
    </motion.div>
  );
}
export function DockIcon({ children, className, magnification = 1.12, distance = 110, mouseX, disableMagnification }: {
  children: React.ReactNode; className?: string; magnification?: number; distance?: number;
  mouseX?: MotionValue<number>; disableMagnification?: boolean;
}) {
  const ref = useRef<HTMLSpanElement>(null);
  const fallback = useMotionValue(Infinity);
  const distanceCalc = useTransform(mouseX ?? fallback, (val: number) => {
    const bounds = ref.current?.getBoundingClientRect() ?? { x: 0, width: 0 };
    return val - bounds.x - bounds.width / 2;
  });
  const target = disableMagnification ? 1 : magnification;
  const scaleTransform = useTransform(distanceCalc, [-distance, 0, distance], [1, target, 1]);
  const scale = useSpring(scaleTransform, { mass: 0.1, stiffness: 170, damping: 14 });
  return (
    <motion.span ref={ref} className={cn("magic-dock-icon", className)} style={{ scale }}>
      {children}
    </motion.span>
  );
}

/* ---------------- Lens ---------------- */
// Hover zoom lens for the offer gallery (desktop pointer only; the
// existing tap-to-fullscreen behaviour is untouched on touch).
export function Lens({ children, zoomFactor = 1.6, lensSize = 180, duration = 0.15, ariaLabel = "Zoom area" }: {
  children: React.ReactNode; zoomFactor?: number; lensSize?: number; duration?: number; ariaLabel?: string;
}) {
  const [hovering, setHovering] = useState(false);
  const [pos, setPos] = useState({ x: 0, y: 0 });
  const reduce = useReducedMotion();
  const maskImage = useMotionTemplate`radial-gradient(circle ${lensSize / 2}px at ${pos.x}px ${pos.y}px, black 100%, transparent 100%)`;
  const onMove = useCallback((e: React.MouseEvent<HTMLDivElement>) => {
    const rect = e.currentTarget.getBoundingClientRect();
    setPos({ x: e.clientX - rect.left, y: e.clientY - rect.top });
  }, []);
  return (
    <div className="magic-lens" role="region" aria-label={ariaLabel}
      onMouseEnter={(e) => { if (e.currentTarget.matches(":hover") && matchMedia("(hover: hover) and (pointer: fine)").matches) setHovering(true); }}
      onMouseLeave={() => setHovering(false)} onMouseMove={onMove}>
      {children}
      <AnimatePresence>
        {hovering && !reduce && (
          <motion.div aria-hidden="true" className="magic-lens-zoom"
            initial={{ opacity: 0, scale: 0.7 }} animate={{ opacity: 1, scale: 1 }} exit={{ opacity: 0, scale: 0.85 }}
            transition={{ duration }}
            style={{ maskImage, WebkitMaskImage: maskImage, transformOrigin: `${pos.x}px ${pos.y}px` }}>
            <div className="magic-lens-inner" style={{ transform: `scale(${zoomFactor})`, transformOrigin: `${pos.x}px ${pos.y}px` }}>
              {children}
            </div>
          </motion.div>
        )}
      </AnimatePresence>
    </div>
  );
}

/* ---------------- Hero Video Dialog ---------------- */
// Thumbnail + play button; the real player (children) mounts only
// inside the dialog, so no video loads before the tap.
export function HeroVideoDialog({ children, thumbnailSrc, thumbnailAlt = "", className, animationStyle = "from-center", playLabel = "Play video", closeLabel = "Close video" }: {
  children: React.ReactNode; thumbnailSrc: string; thumbnailAlt?: string; className?: string;
  animationStyle?: "from-center" | "from-bottom" | "fade"; playLabel?: string; closeLabel?: string;
}) {
  const [open, setOpen] = useState(false);
  const playRef = useRef<HTMLButtonElement>(null);
  const closeRef = useRef<HTMLButtonElement>(null);
  const reduce = useReducedMotion();
  useEffect(() => {
    if (!open) return;
    const play = playRef.current;
    closeRef.current?.focus();
    const onKey = (e: KeyboardEvent) => { if (e.key === "Escape") setOpen(false); };
    document.addEventListener("keydown", onKey);
    const prevOverflow = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    return () => {
      document.removeEventListener("keydown", onKey);
      document.body.style.overflow = prevOverflow;
      play?.focus();
    };
  }, [open ]);
  const variants = {
    "from-center": { initial: { scale: 0.92, opacity: 0 }, animate: { scale: 1, opacity: 1 }, exit: { scale: 0.95, opacity: 0 } },
    "from-bottom": { initial: { y: 48, opacity: 0 }, animate: { y: 0, opacity: 1 }, exit: { y: 48, opacity: 0 } },
    fade: { initial: { opacity: 0 }, animate: { opacity: 1 }, exit: { opacity: 0 } },
  }[animationStyle];
  return (
    <div className={cn("magic-hero-video", className)}>
      <button ref={playRef} type="button" className="magic-hero-video-thumb" aria-label={playLabel} onClick={() => setOpen(true)}>
        <img src={thumbnailSrc} alt={thumbnailAlt} width="720" height="405" loading="lazy" decoding="async" referrerPolicy="no-referrer" />
        <span className="magic-hero-video-play" aria-hidden="true">
          <svg viewBox="0 0 24 24" fill="currentColor"><path d="M8 5.5v13l11-6.5z" /></svg>
        </span>
      </button>
      <AnimatePresence>
        {open && (
          <motion.div className="magic-hero-video-overlay" role="dialog" aria-modal="true" aria-label={playLabel}
            initial={{ opacity: 0 }} animate={{ opacity: 1 }} exit={{ opacity: 0 }}
            transition={{ duration: reduce ? 0 : 0.2 }} onClick={() => setOpen(false)}>
            <motion.div className="magic-hero-video-frame"
              initial={reduce ? { opacity: 0 } : variants.initial}
              animate={variants.animate} exit={reduce ? { opacity: 0 } : variants.exit}
              transition={{ type: "spring", damping: 30, stiffness: 300 }}
              onClick={(e) => e.stopPropagation()}>
              <button ref={closeRef} type="button" className="magic-hero-video-close" aria-label={closeLabel} onClick={() => setOpen(false)}>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round"><path d="M6 6l12 12M18 6L6 18" /></svg>
              </button>
              <div className="magic-hero-video-body">{children}</div>
            </motion.div>
          </motion.div>
        )}
      </AnimatePresence>
    </div>
  );
}

/* ---------------- Rainbow Button ---------------- */
// Animated rainbow border + glow under the button, registry colours,
// slower speed to stay contained on a commerce CTA.
export function RainbowButton({ children, className, href, rel, onClick, speed = "6s", ...props }: {
  children: React.ReactNode; className?: string; href?: string; rel?: string;
  onClick?: React.MouseEventHandler; speed?: string;
} & React.HTMLAttributes<HTMLElement>) {
  const style = { ["--magic-rainbow-speed" as any]: speed } as React.CSSProperties;
  if (href) {
    return <a href={href} rel={rel} onClick={onClick} style={style} className={cn("magic-rainbow-btn", className)} {...props}>{children}</a>;
  }
  return <button type="button" onClick={onClick} style={style} className={cn("magic-rainbow-btn", className)} {...props}>{children}</button>;
}

/* ---------------- Ripple Button ---------------- */
type RippleItem = { x: number; y: number; size: number; key: number };
export function RippleButton({ children, className, rippleColor = "#ffffff", duration = "600ms", onClick, disabled, ...props }: {
  children: React.ReactNode; className?: string; rippleColor?: string; duration?: string;
  onClick?: React.MouseEventHandler<HTMLButtonElement>; disabled?: boolean;
} & React.ButtonHTMLAttributes<HTMLButtonElement>) {
  const [ripples, setRipples] = useState<RippleItem[]>([]);
  const nextKey = useRef(0);
  const reduce = useReducedMotion();
  const remove = useCallback((key: number) => setRipples((prev) => prev.filter((r) => r.key !== key)), []);
  const handleClick = (event: React.MouseEvent<HTMLButtonElement>) => {
    if (!reduce) {
      const button = event.currentTarget;
      const rect = button.getBoundingClientRect();
      const size = Math.hypot(rect.width, rect.height) * 1.05;
      const center = event.detail === 0;
      const x = (center ? rect.width / 2 : event.clientX - rect.left) - size / 2;
      const y = (center ? rect.height / 2 : event.clientY - rect.top) - size / 2;
      const key = nextKey.current++;
      setRipples((prev) => [...prev, { x, y, size, key }]);
      setTimeout(() => remove(key), parseFloat(duration) * (duration.endsWith("ms") ? 1 : 1000));
    }
    onClick?.(event);
  };
  const tint = (percent: number) => `color-mix(in srgb, ${rippleColor} ${percent}%, transparent)`;
  return (
    <button type="button" disabled={disabled} onClick={handleClick} className={cn("magic-ripple-btn", className)} {...props}>
      <span className="magic-ripple-label">{children}</span>
      <span className="magic-ripple-layer" aria-hidden="true">
        {ripples.map((r) => (
          <span key={r.key} className="magic-ripple-wave"
            style={{
              width: r.size, height: r.size, top: r.y, left: r.x,
              backgroundImage: `radial-gradient(closest-side, ${tint(16)}, ${tint(34)} 62%, ${tint(50)} 80%, ${tint(95)} 92%, ${tint(60)} 96%, transparent)`,
              ["--magic-ripple-duration" as any]: duration,
            }} />
        ))}
      </span>
    </button>
  );
}

/* ---------------- Shimmer Button ---------------- */
export function ShimmerButton({ children, className, href, shimmerColor = "#ffffff", shimmerDuration = "3.5s", background = "rgba(23,23,28,1)", ...props }: {
  children: React.ReactNode; className?: string; href?: string;
  shimmerColor?: string; shimmerDuration?: string; background?: string;
} & React.HTMLAttributes<HTMLElement>) {
  const style = {
    ["--magic-shimmer-color" as any]: shimmerColor,
    ["--magic-shimmer-speed" as any]: shimmerDuration,
    ["--magic-shimmer-bg" as any]: background,
  } as React.CSSProperties;
  const inner = (
    <>
      <span className="magic-shimmer-spark" aria-hidden="true"><span /></span>
      <span className="magic-shimmer-label">{children}</span>
      <span className="magic-shimmer-highlight" aria-hidden="true" />
      <span className="magic-shimmer-backdrop" aria-hidden="true" />
    </>
  );
  if (href) return <a href={href} style={style} className={cn("magic-shimmer-btn", className)} {...props}>{inner}</a>;
  return <button type="button" style={style} className={cn("magic-shimmer-btn", className)} {...props}>{inner}</button>;
}

/* ---------------- Magic Card ---------------- */
// Spotlight border/glow following the pointer. Gradient mode only,
// colours toned to the site accent/gold instead of the registry pink.
export function MagicCard({ children, className, gradientSize = 220, gradientColor = "rgba(22,119,255,.16)", gradientFrom = "#1677ff", gradientTo = "#d4af37" }: {
  children: React.ReactNode; className?: string; gradientSize?: number;
  gradientColor?: string; gradientFrom?: string; gradientTo?: string;
}) {
  const reduce = useReducedMotion();
  const mouseX = useMotionValue(-gradientSize);
  const mouseY = useMotionValue(-gradientSize);
  const borderBackground = useMotionTemplate`radial-gradient(${gradientSize}px circle at ${mouseX}px ${mouseY}px, ${gradientFrom}, ${gradientTo}, transparent 70%)`;
  const gradientBackground = useMotionTemplate`radial-gradient(${gradientSize}px circle at ${mouseX}px ${mouseY}px, ${gradientColor}, transparent 100%)`;
  const onMove = (e: React.PointerEvent<HTMLDivElement>) => {
    if (reduce || e.pointerType !== "mouse") return;
    const rect = e.currentTarget.getBoundingClientRect();
    mouseX.set(e.clientX - rect.left);
    mouseY.set(e.clientY - rect.top);
  };
  const onLeave = () => { mouseX.set(-gradientSize); mouseY.set(-gradientSize); };
  return (
    <div className={cn("magic-card", className)} onPointerMove={onMove} onPointerLeave={onLeave}>
      <motion.div aria-hidden="true" className="magic-card-border" style={{ background: borderBackground }} />
      <motion.div aria-hidden="true" className="magic-card-glow" style={{ background: gradientBackground }} />
      <div className="magic-card-body">{children}</div>
    </div>
  );
}

/* ---------------- Border Beam ---------------- */
export function BorderBeam({ size = 90, duration = 9, delay = 0, colorFrom = "#d4af37", colorTo = "#1677ff", borderWidth = 1.5, className }: {
  size?: number; duration?: number; delay?: number; colorFrom?: string; colorTo?: string;
  borderWidth?: number; className?: string;
}) {
  const reduce = useReducedMotion();
  if (reduce) return null;
  return (
    <div aria-hidden="true" className="magic-border-beam" style={{ ["--magic-beam-width" as any]: `${borderWidth}px` }}>
      <motion.div className={cn("magic-border-beam-dot", className)}
        style={{ width: size, offsetPath: `rect(0 auto auto 0 round ${size}px)`, ["--magic-beam-from" as any]: colorFrom, ["--magic-beam-to" as any]: colorTo } as any}
        initial={{ offsetDistance: "0%" }}
        animate={{ offsetDistance: ["0%", "100%"] }}
        transition={{ repeat: Infinity, ease: "linear", duration, delay: -delay }} />
    </div>
  );
}

/* ---------------- Animated List ---------------- */
// Registry reveals items one by one; here every item is present from
// the start (search suggestions must not wait) and only the entrance
// is staggered, which is the part that fits a live suggestion list.
export function AnimatedListItem({ children, index = 0, className }: {
  children: React.ReactNode; index?: number; className?: string;
}) {
  const reduce = useReducedMotion();
  return (
    <motion.div layout className={className}
      initial={reduce ? false : { scale: 0.96, opacity: 0, y: -4 }}
      animate={{ scale: 1, opacity: 1, y: 0 }}
      exit={reduce ? undefined : { scale: 0.96, opacity: 0 }}
      transition={{ type: "spring", stiffness: 350, damping: 34, delay: Math.min(index, 8) * 0.04 }}>
      {children}
    </motion.div>
  );
}
export function AnimatedList({ children, className }: { children: React.ReactNode; className?: string }) {
  return <div className={className}><AnimatePresence initial={false}>{children}</AnimatePresence></div>;
}

/* ---------------- Number Ticker ---------------- */
export function NumberTicker({ value, startValue = 0, delay = 0, decimalPlaces = 0, className, locale = "en-US" }: {
  value: number; startValue?: number; delay?: number; decimalPlaces?: number;
  className?: string; locale?: string;
}) {
  const ref = useRef<HTMLSpanElement>(null);
  const reduce = useReducedMotion();
  const motionValue = useMotionValue(startValue);
  const springValue = useSpring(motionValue, { damping: 60, stiffness: 100 });
  const isInView = useInView(ref, { once: true, margin: "0px" });
  const format = useCallback((v: number) => new Intl.NumberFormat(locale, {
    minimumFractionDigits: decimalPlaces, maximumFractionDigits: decimalPlaces,
  }).format(Number(v.toFixed(decimalPlaces))), [locale, decimalPlaces]);
  useEffect(() => {
    if (!isInView) return;
    if (reduce) { if (ref.current) ref.current.textContent = format(value); return; }
    const t = setTimeout(() => motionValue.set(value), delay * 1000);
    return () => clearTimeout(t);
  }, [isInView, value, delay, motionValue, reduce, format]);
  useEffect(() => springValue.on("change", (latest) => {
    if (ref.current) ref.current.textContent = format(latest);
  }), [springValue, format]);
  return <span ref={ref} className={cn("magic-number-ticker", className)}>{format(reduce ? value : startValue)}</span>;
}

/* ---------------- Dot Pattern ---------------- */
export function DotPattern({ width = 22, height = 22, cr = 1, className, glow = false }: {
  width?: number; height?: number; cr?: number; className?: string; glow?: boolean;
}) {
  const id = useId().replace(/[^a-zA-Z0-9]/g, "");
  const reduce = useReducedMotion();
  const ref = useRef<SVGSVGElement>(null);
  const [dims, setDims] = useState({ width: 0, height: 0 });
  useEffect(() => {
    const update = () => {
      if (ref.current) {
        const r = ref.current.getBoundingClientRect();
        setDims({ width: r.width, height: r.height });
      }
    };
    update();
    window.addEventListener("resize", update);
    return () => window.removeEventListener("resize", update);
  }, []);
  const cols = Math.ceil(dims.width / width);
  const rows = Math.ceil(dims.height / height);
  const dots = useMemo(() => Array.from({ length: cols * rows }, (_, i) => ({
    x: (i % cols) * width + 1, y: Math.floor(i / cols) * height + 1,
    delay: (i % 7) * 0.6, duration: 2.6 + (i % 5) * 0.5,
  })), [cols, rows, width, height]);
  const animated = glow && !reduce;
  return (
    <svg ref={ref} aria-hidden="true" className={cn("magic-dot-pattern", className)}>
      <defs>
        <radialGradient id={`${id}-g`}>
          <stop offset="0%" stopColor="currentColor" stopOpacity="1" />
          <stop offset="100%" stopColor="currentColor" stopOpacity="0" />
        </radialGradient>
      </defs>
      {dots.map((d) => animated ? (
        <motion.circle key={`${d.x}-${d.y}`} cx={d.x} cy={d.y} r={cr} fill={`url(#${id}-g)`}
          initial={{ opacity: 0.35 }} animate={{ opacity: [0.35, 0.9, 0.35] }}
          transition={{ duration: d.duration, repeat: Infinity, repeatType: "reverse", delay: d.delay, ease: "easeInOut" }} />
      ) : (
        <circle key={`${d.x}-${d.y}`} cx={d.x} cy={d.y} r={cr} fill="currentColor" />
      ))}
    </svg>
  );
}

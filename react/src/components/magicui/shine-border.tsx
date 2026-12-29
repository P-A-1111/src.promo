// Magic UI style: Shine Border — slow light sweep on the border,
// pure CSS, disabled under prefers-reduced-motion via deals.css.
import type { ReactNode } from "react";

export function ShineBorder({ children, className }: { children: ReactNode; className?: string }) {
  return <div className={`shine-border ${className || ""}`}>{children}</div>;
}

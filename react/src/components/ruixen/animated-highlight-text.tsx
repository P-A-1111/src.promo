// Ruixen UI style: Animated Highlight Text, adapted to palv dark tokens.
// Source library: https://21st.dev/@ruixen.ui/library/ruixen-ui
import type { ReactNode } from "react";

export function AnimatedHighlightText({ children }: { children: ReactNode }) {
  return (
    <span className="ruixen-highlight">
      {children}
      <svg viewBox="0 0 220 12" preserveAspectRatio="none" aria-hidden="true">
        <path d="M3 9C60 3 160 3 217 8" fill="none" stroke="#1677ff" strokeWidth="5" strokeLinecap="round" />
      </svg>
    </span>
  );
}

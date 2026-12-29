// Untitled UI React (MIT) — badge types, trimmed to colors SRC uses.
import type { ComponentType } from "react";
export type IconComponentType = ComponentType<{ className?: string; strokeWidth?: string | number }>;
export type Sizes = "sm" | "md" | "lg";
export type BadgeColors = "gray" | "warning" | "success";
export const badgeTypes = { pillColor: "pill-color", badgeColor: "color", badgeModern: "modern" } as const;
export type BadgeTypes = typeof badgeTypes[keyof typeof badgeTypes];
export type BadgeTypeToColorMap<T> = { [K in BadgeTypes]: BadgeColors };
export type FlagTypes = string;

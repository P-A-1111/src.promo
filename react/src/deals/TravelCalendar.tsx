import { useEffect, useMemo, useState } from "react";
// @ts-ignore - react-infinite-calendar ships no types
import InfiniteCalendar, { Calendar, withRange } from "react-infinite-calendar";
import "react-infinite-calendar/styles.css";
import { Button } from "@heroui/react/button";
import { ToggleButton } from "@heroui/react/toggle-button";

const RangeCalendar = withRange(Calendar);
const iso = (d?: Date | null) => d ? `${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,"0")}-${String(d.getDate()).padStart(2,"0")}` : "";
const parse = (s?: string | null) => { if (!s) return null; const d = new Date(s + "T12:00:00"); return isNaN(d.getTime()) ? null : d; };
const fmt = (d?: Date | null) => d ? d.toLocaleDateString(undefined, { day: "numeric", month: "short" }) : "Add date";

export default function TravelCalendar({ startName, endName, startLabel, endLabel, initialStart, initialEnd, flexName }: {
  startName: string; endName: string; startLabel: string; endLabel: string;
  initialStart?: string | null; initialEnd?: string | null; flexName?: string;
}) {
  const [start, setStart] = useState<Date | null>(() => parse(initialStart));
  const [end, setEnd] = useState<Date | null>(() => parse(initialEnd));
  const [open, setOpen] = useState(false);
  const [flex, setFlex] = useState("0");
  const [wide, setWide] = useState(true);
  useEffect(() => {
    const mq = matchMedia("(max-width: 720px)");
    const sync = () => setWide(!mq.matches);
    sync(); mq.addEventListener("change", sync);
    return () => mq.removeEventListener("change", sync);
  }, []);
  useEffect(() => {
    if (!open) return;
    const esc = (e: KeyboardEvent) => e.key === "Escape" && setOpen(false);
    addEventListener("keydown", esc);
    return () => removeEventListener("keydown", esc);
  }, [open ]);
  const today = useMemo(() => new Date(), []);
  const nights = start && end ? Math.round((end.getTime() - start.getTime()) / 864e5) : 0;
  const onSelect = (e: any) => {
    if (e?.eventType === 1) { setStart(e.start); setEnd(null); }
    else if (e?.eventType === 2) { setStart(e.start); setEnd(e.end); }
  };
  return (
    <span className="travel-field src-cal-field">
      <span>{startLabel} → {endLabel}</span>
      <input type="hidden" name={startName} value={iso(start)} required />
      <input type="hidden" name={endName} value={iso(end)} />
      {flexName && <input type="hidden" name={flexName} value={flex} />}
      <Button variant="secondary" className="src-cal-btn" onPress={() => setOpen(true)} aria-haspopup="dialog">
        <b>{fmt(start)}</b><span aria-hidden="true">→</span><b>{fmt(end)}</b>
        {nights > 0 && <small>{nights} night{nights > 1 ? "s" : ""}</small>}
        {flex !== "0" && <small>± {flex}d</small>}
      </Button>
      {open && (
        <span className="src-cal-overlay" role="dialog" aria-modal="true" aria-label="Choose dates" onClick={() => setOpen(false)}>
          <span className="src-cal-card src-ical" onClick={(e) => e.stopPropagation()}>
            <span className="src-cal-head">
              <strong>{start ? fmt(start) : "Pick departure"}{end ? ` → ${fmt(end)}` : start ? " · pick return" : ""}</strong>
              <Button isIconOnly variant="ghost" size="sm" className="src-cal-x" onPress={() => setOpen(false)} aria-label="Close">✕</Button>
            </span>
            <InfiniteCalendar
              Component={RangeCalendar}
              width={wide ? 640 : Math.min(360, innerWidth - 64)}
              height={wide ? 420 : 380}
              selected={start ? { start, end: end || start } : false}
              onSelect={onSelect}
              minDate={today}
              min={today}
              theme={{
                accentColor: "#ffffff",
                floatingNav: { background: "rgba(28,28,30,.92)", chevron: "#f5f5f7", color: "#f5f5f7" },
                headerColor: "#111113",
                selectionColor: "#ffffff",
                textColor: { active: "#000000", default: "#f5f5f7" },
                todayColor: "#48484a",
                weekdayColor: "#1c1c1e",
              }}
            />
            {flexName && (
              <span className="src-cal-flex" role="group" aria-label="Flexible dates">
                {[["0","Exact dates"],["1","± 1 day"],["3","± 3 days"],["7","± 7 days"],["14","± 14 days"]].map(([v,l]) => (
                  <ToggleButton key={v} isSelected={flex === v} className={flex === v ? "on" : ""} onPress={() => setFlex(v)}>{l}</ToggleButton>
                ))}
              </span>
            )}
            <span className="src-cal-foot">
              <Button variant="ghost" className="src-cal-clear" onPress={() => { setStart(null); setEnd(null); setFlex("0"); }}>Clear</Button>
              <Button variant="primary" className="src-cal-apply" onPress={() => setOpen(false)}>Apply</Button>
            </span>
          </span>
        </span>
      )}
    </span>
  );
}

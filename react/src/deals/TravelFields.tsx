import { useEffect, useMemo, useState } from "react";
import { Command } from "cmdk";
import { Input } from "@heroui/react/input";
import { Label } from "@heroui/react/label";
import { ListBox } from "@heroui/react/list-box";
import { ListBoxItem } from "@heroui/react/list-box-item";
import { Select } from "@heroui/react/select";
import { NumberField } from "@heroui/react/number-field";
import { TextField } from "@heroui/react/textfield";
import { Button } from "@heroui/react/button";

export type Airport = [string, string, string, number, number, string?, string?];
type Item = { id: string; city: string; airport: string; place?: string };

export function AirportCombo({ name, label, initial, airports, popular, geo }: {
  name: string; label: string; initial: string; airports: Airport[]; popular: string[]; geo?: boolean;
}) {
  const found = airports.find((a) => a[0] === initial.toUpperCase());
  const [code, setCode] = useState(found ? found[0] : initial.toUpperCase());
  const [text, setText] = useState(found ? `${found[1]} (${found[0]})` : initial);
  // Three sources combined: Travelpayouts Places (live), OpenFlights +
  // OurAirports (merged dataset, lazy chunk so home stays light).
  const [dataset, setDataset] = useState<Airport[]>(airports);
  const [live, setLive] = useState<Item[]>([]);
  useEffect(() => { let dead = false;
    import("./airports.json").then((m) => { if (!dead) setDataset(m.default as unknown as Airport[]); }).catch(() => {});
    return () => { dead = true; };
  }, []);
  useEffect(() => {
    const term = text.trim();
    if (term.length < 2 || /\([A-Z]{3}\)$/.test(term)) { setLive([]); return; }
    const t = setTimeout(() => {
      fetch(`https://autocomplete.travelpayouts.com/places2?term=${encodeURIComponent(term)}&locale=en&types[]=city&types[]=airport`)
        .then((r) => r.json()).then((rows: any[]) => setLive((rows || []).filter((r) => r.code).slice(0, 8).map((r) => ({
          id: r.code, city: r.type === "airport" ? (r.city_name || r.name) : r.name,
          airport: r.main_airport_name || r.name, place: [r.state_code, r.country_name].filter(Boolean).join(', '),
        })))).catch(() => setLive([]));
    }, 250);
    return () => clearTimeout(t);
  }, [text]);
  const items: Item[] = useMemo(() => {
    const q = text.trim().toLowerCase().replace(/\s*\([a-z]{3}\)$/, "");
    const local = dataset.filter((a) => !q || `${a[0]} ${a[1]} ${a[2]}`.toLowerCase().includes(q))
      .slice(0, 30).map((a) => ({ id: a[0], city: a[1], airport: a[2], place: [a[6], a[5]].filter(Boolean).join(', ') }));
    const seen = new Set<string>(); const out: Item[] = [];
    for (const it of [...live, ...local]) { if (!seen.has(it.id)) { seen.add(it.id); out.push(it); } }
    return out.slice(0, 30);
  }, [dataset, live, text]);
  const pick = (c: string) => {
    const a = dataset.find((x) => x[0] === c) || airports.find((x) => x[0] === c);
    if (a) { setCode(a[0]); setText(`${a[1]} (${a[0]})`); }
    else { const l = live.find((x) => x.id === c); if (l) { setCode(l.id); setText(`${l.city} (${l.id})`); } }
  };
  const useGeo = () => navigator.geolocation?.getCurrentPosition((pos) => {
    let best = airports[0], bd = 1e9;
    for (const a of airports) { const d = (a[3] - pos.coords.latitude) ** 2 + (a[4] - pos.coords.longitude) ** 2; if (d < bd) { bd = d; best = a; } }
    pick(best[0]);
  }, () => {}, { timeout: 8000 });
  const [open, setOpen] = useState(false);
  return (
    <span className="travel-field airport-field">
      <input type="hidden" name={name} value={code} required />
      <Label>{label}</Label>
      <span className="src-cmdk-wrap">
        <Command shouldFilter={false} label={`${label} city or airport`} className="src-cmdk"
          onKeyDown={(e) => {
            if (["ArrowDown","ArrowUp","PageDown","PageUp","Home","End"].includes(e.key)) { e.preventDefault(); setOpen(true); }
            if (e.key === "Escape") { e.preventDefault(); setOpen(false); }
            if (e.key === "Enter" && open) e.preventDefault();
          }}>
          <Command.Input value={text} placeholder="City or airport" autoComplete="off"
            onFocus={() => setOpen(true)} onBlur={(e) => { if (!e.currentTarget.closest(".src-cmdk-wrap")?.contains(e.relatedTarget as Node)) setTimeout(() => setOpen(false), 180); }}
            onValueChange={(v) => { setText(v); setOpen(true); const m = v.toUpperCase().match(/\b[A-Z]{3}\b/); setCode(m ? m[0] : v.toUpperCase().slice(0, 3)); }} />
          {open && (
            <Command.List className="src-cmdk-list">
              <Command.Empty>No city or airport found.</Command.Empty>
              {geo && <Command.Item value="__geo" onSelect={useGeo} className="src-list-item">◎ Use current location</Command.Item>}
              <Command.Group heading="Cities & airports">
                {items.map((item) => (
                  <Command.Item key={item.id} value={`${item.city} (${item.id}) ${item.airport}`}
                    onSelect={() => { pick(item.id); setOpen(false); }} className="src-list-item">
                    <span className="src-airport-main"><b>{item.city} ({item.id})</b><small>{item.airport}{item.place ? ` · ${item.place}` : ""}</small></span>
                    {popular.includes(item.id) && <span className="src-popular">Popular</span>}
                  </Command.Item>
                ))}
              </Command.Group>
            </Command.List>
          )}
        </Command>
      </span>
    </span>
  );
}

export function TravelSelect({ name, label, initial, options }: {
  name: string; label: string; initial: string; options: [string, string][];
}) {
  const [v, setV] = useState(initial);
  const items = options.map(([id, text]) => ({ id, text }));
  return (
    <span className="travel-field">
      <input type="hidden" name={name} value={v} />
      <Select aria-label={label} items={items} selectedKey={v} onSelectionChange={(k) => setV(String(k ?? ""))} className="src-select">
        <Label>{label}</Label>
        <Select.Trigger><Select.Value /><Select.Indicator /></Select.Trigger>
        <Select.Popover className="src-popover">
          <ListBox items={items} aria-label={label}>
            {(item: { id: string; text: string }) => <ListBoxItem id={item.id} textValue={item.text} className="src-list-item">{item.text}</ListBoxItem>}
          </ListBox>
        </Select.Popover>
      </Select>
    </span>
  );
}

export function TravelNumber({ name, label, initial, min, max }: {
  name: string; label: React.ReactNode; initial: number; min: number; max: number;
}) {
  return (
    <span className="travel-field">
      <NumberField name={name} defaultValue={initial} minValue={min} maxValue={max} className="src-number">
        <Label>{label}</Label>
        <NumberField.Group>
          <NumberField.DecrementButton aria-label="Decrease" />
          <NumberField.Input />
          <NumberField.IncrementButton aria-label="Increase" />
        </NumberField.Group>
      </NumberField>
    </span>
  );
}

export function TravelText({ name, label, initial, placeholder }: {
  name: string; label: React.ReactNode; initial: string; placeholder: string;
}) {
  return (
    <span className="travel-field">
      <TextField name={name} defaultValue={initial} isRequired className="src-text">
        <Label>{label}</Label>
        <Input placeholder={placeholder} />
      </TextField>
    </span>
  );
}

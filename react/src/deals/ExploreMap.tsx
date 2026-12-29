import { useEffect, useRef, useState } from "react";
import { Link } from "@heroui/react/link";

// MapLibre GL + MapTiler style (Pietro, 2026-12-27).
// The MapTiler key is a public browser key. It is read, in order, from:
//   1. <meta name="maptiler-key" content="..."> in deals.html
//   2. VITE_MAPTILER_KEY at build time
// Without a key the map area falls back to the price pins, so the page
// never breaks. Generate a free key at https://cloud.maptiler.com/account/keys
// and paste it into the meta tag (restrict it to src.promo in MapTiler).
export function maptilerKey(): string {
  const meta = document.querySelector<HTMLMetaElement>('meta[name="maptiler-key"]')?.content?.trim();
  if (meta) return meta;
  return ((import.meta as any).env?.VITE_MAPTILER_KEY as string | undefined)?.trim() || "";
}

export type MapPin = { code: string; city: string; lat: number; lng: number; label: string; href: string };

export default function ExploreMap({ pins, origin }: { pins: MapPin[]; origin: MapPin | null }) {
  const boxRef = useRef<HTMLDivElement>(null);
  const [ready, setReady] = useState(false);
  const key = maptilerKey();

  useEffect(() => {
    if (!key || !boxRef.current) return;
    let map: any;
    let dead = false;
    (async () => {
      const maplibregl = (await import("maplibre-gl")).default;
      await import("maplibre-gl/dist/maplibre-gl.css");
      if (dead || !boxRef.current) return;
      map = new maplibregl.Map({
        container: boxRef.current,
        style: `https://api.maptiler.com/maps/streets-v2-dark/style.json?key=${encodeURIComponent(key)}`,
        center: origin ? [origin.lng, origin.lat] : [-30, 15],
        zoom: 1.6,
        attributionControl: { compact: true },
      });
      map.addControl(new maplibregl.NavigationControl({ showCompass: false }), "top-right");
      map.on("load", () => {
        if (dead) return;
        setReady(true);
        const bounds = new maplibregl.LngLatBounds();
        for (const p of pins) {
          const el = document.createElement("a");
          el.className = "map-pin map-pin-gl";
          el.href = p.href;
          el.textContent = p.label;
          el.title = p.city;
          new maplibregl.Marker({ element: el }).setLngLat([p.lng, p.lat]).addTo(map);
          bounds.extend([p.lng, p.lat]);
        }
        if (origin) bounds.extend([origin.lng, origin.lat]);
        if (!bounds.isEmpty()) map.fitBounds(bounds, { padding: 56, maxZoom: 4, duration: 0 });
      });
    })().catch(() => { /* fallback pins stay visible */ });
    return () => { dead = true; try { map?.remove(); } catch { /* noop */ } };
    // pins labels update in place via the fallback layer until ready
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [key]);

  return (
    <div className="explore-map" role="img" aria-label="Destination price map">
      <div ref={boxRef} className="explore-map-gl" />
      {!ready && pins.map((p) => {
        const x = ((p.lng + 180) / 360) * 100;
        const y = ((90 - p.lat) / 180) * 100;
        return (
          <Link key={p.code} className="map-pin" style={{ left: x + "%", top: y + "%" }} href={p.href} aria-label={p.city}>
            {p.label}
          </Link>
        );
      })}
    </div>
  );
}

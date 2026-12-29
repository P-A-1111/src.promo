import { renderToString } from "react-dom/server";
import App from "./App";
export function render(slug: string) { return renderToString(<App slug={slug} />); }

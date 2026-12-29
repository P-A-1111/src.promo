// Shared component layer for src.promo (Pietro 2026-12-27: everything with
// a component, HeroUI preferred). Every hand-rolled UI pattern that used
// to live inline in App.tsx routes through here: modal, tooltip, toast,
// accordion/FAQ, breadcrumbs, avatar, badge, separator, spinner and the
// locale select. Travel keeps cmdk + react-infinite-calendar + MapTiler.
import { Modal } from "@heroui/react/modal";
import { Tooltip } from "@heroui/react/tooltip";
import { Accordion } from "@heroui/react/accordion";
import { Breadcrumbs } from "@heroui/react/breadcrumbs";
import { Avatar } from "@heroui/react/avatar";
import { Badge } from "@heroui/react/badge";
import { Separator } from "@heroui/react/separator";
import { Spinner } from "@heroui/react/spinner";
import { Select } from "@heroui/react/select";
import { ListBox } from "@heroui/react/list-box";
import { ListBoxItem } from "@heroui/react/list-box-item";
import { Toast, toast } from "@heroui/react/toast";
import { Dropdown } from "@heroui/react/dropdown";

export { Modal, Tooltip, Accordion, Breadcrumbs, Avatar, Badge, Separator, Spinner, Toast, toast, Dropdown };

/** HeroUI modal shell used by checkout, photo viewer and trip dialogs. */
export function SrcModal({ open, onClose, label, className, children }: {
  open: boolean; onClose: () => void; label: string; className?: string; children: React.ReactNode;
}) {
  return (
    <Modal isOpen={open} onOpenChange={(v: boolean) => { if (!v) onClose(); }}>
      <Modal.Backdrop className="src-modal-backdrop">
        <Modal.Container className="src-modal-container">
          <Modal.Dialog aria-label={label} className={className || "src-modal-dialog"}>
            {children}
          </Modal.Dialog>
        </Modal.Container>
      </Modal.Backdrop>
    </Modal>
  );
}

/** HeroUI tooltip wrapper for icon badges, flags and icon buttons. */
export function SrcTip({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <Tooltip delay={250} closeDelay={80}>
      <Tooltip.Trigger>{children}</Tooltip.Trigger>
      <Tooltip.Content className="src-tooltip">{label}</Tooltip.Content>
    </Tooltip>
  );
}

/** HeroUI select used by locale (language/country/currency) pickers. */
export function SrcSelect({ label, value, options, onChange, className }: {
  label: string; value: string; options: { id: string; text: string }[];
  onChange: (v: string) => void; className?: string;
}) {
  return (
    <Select aria-label={label} items={options} selectedKey={value}
      onSelectionChange={(k) => onChange(String(k ?? ""))} className={className || "src-select locale-select"}>
      <Select.Trigger><Select.Value /><Select.Indicator /></Select.Trigger>
      <Select.Popover className="src-popover">
        <ListBox items={options} aria-label={label}>
          {(item: { id: string; text: string }) => (
            <ListBoxItem id={item.id} textValue={item.text} className="src-list-item">{item.text}</ListBoxItem>
          )}
        </ListBox>
      </Select.Popover>
    </Select>
  );
}

/** FAQ / description accordion on HeroUI Accordion. */
export function SrcAccordion({ items }: { items: { id: string; title: React.ReactNode; body: React.ReactNode }[] }) {
  return (
    <Accordion className="src-accordion">
      {items.map((it) => (
        <Accordion.Item key={it.id} id={it.id}>
          <Accordion.Heading><Accordion.Trigger>{it.title}<Accordion.Indicator /></Accordion.Trigger></Accordion.Heading>
          <Accordion.Panel><Accordion.Body>{it.body}</Accordion.Body></Accordion.Panel>
        </Accordion.Item>
      ))}
    </Accordion>
  );
}

export function SrcCrumbs({ items }: { items: { label: string; href?: string }[] }) {
  return (
    <Breadcrumbs className="src-crumbs" aria-label="Breadcrumb">
      {items.map((it, i) => (
        <Breadcrumbs.Item key={i} href={it.href} isCurrent={i === items.length - 1}>{it.label}</Breadcrumbs.Item>
      ))}
    </Breadcrumbs>
  );
}

export function notify(message: string) {
  try { toast.success(message); } catch { /* toast provider absent */ }
}

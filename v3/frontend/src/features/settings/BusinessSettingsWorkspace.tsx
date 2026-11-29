import { useEffect, useState } from "react";
import { Clock3, RefreshCw, Save, Store } from "lucide-react";
import { Button, Notice, StatusBadge, Surface } from "../../shared/ui";
import {
  ApiError, getBusinessHours, saveBusinessHoursWeekly, saveBusinessHoursException,
  setBusinessHoursOverride, type BusinessHoursSchedule, type BusinessHoursState,
  type BusinessHoursWindow,
} from "../../shared/api/client";
import "./settings.css";

const weekdays = [
  { iso: "6", label: "شنبه" }, { iso: "7", label: "یکشنبه" },
  { iso: "1", label: "دوشنبه" }, { iso: "2", label: "سه‌شنبه" },
  { iso: "3", label: "چهارشنبه" }, { iso: "4", label: "پنجشنبه" },
  { iso: "5", label: "جمعه" },
];
const channels = [
  { id: "pos" as const, label: "صندوق حضوری", description: "پذیرش سفارش در محل کسب‌وکار" },
  { id: "storefront" as const, label: "فروشگاه اینترنتی", description: "پذیرش سفارش از منوی آنلاین" },
];
const emptySchedule = (): BusinessHoursSchedule => ({ pos: {}, storefront: {} });

function normalizeState(value: BusinessHoursState): BusinessHoursSchedule {
  const result = emptySchedule();
  for (const channel of ["pos", "storefront"] as const) {
    for (const day of Object.keys(value.weekly_schedule?.[channel] ?? {})) {
      result[channel][day] = value.weekly_schedule[channel][day] ?? [];
    }
  }
  return result;
}

export function BusinessSettingsWorkspace() {
  const [schedule, setSchedule] = useState<BusinessHoursSchedule>(emptySchedule);
  const [exceptions, setExceptions] = useState<BusinessHoursState["exceptions"]>([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [exceptionChannel, setExceptionChannel] = useState<"pos" | "storefront">("storefront");
  const [exceptionDate, setExceptionDate] = useState(new Date().toLocaleDateString("en-CA"));
  const [exceptionClosed, setExceptionClosed] = useState(true);
  const [exceptionNote, setExceptionNote] = useState("");
  const [overrideChannel, setOverrideChannel] = useState<"pos" | "storefront">("storefront");
  const [overrideState, setOverrideState] = useState<"open" | "closed">("closed");

  async function load() {
    setLoading(true);
    setError(null);
    try {
      const data = await getBusinessHours();
      setSchedule(normalizeState(data));
      setExceptions(data.exceptions);
    } catch (cause) {
      setError(cause instanceof ApiError ? cause.message : "دریافت ساعات کاری انجام نشد.");
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => { void load(); }, []);

  function updateWindow(channel: "pos" | "storefront", day: string, field: "open" | "close", value: string) {
    setSchedule((current) => {
      const next = { pos: { ...current.pos }, storefront: { ...current.storefront } };
      const existing = next[channel][day]?.[0] ?? { open: "09:00", close: "17:00" };
      next[channel][day] = [{ ...existing, [field]: value }];
      return next;
    });
  }

  function toggleDay(channel: "pos" | "storefront", day: string, enabled: boolean) {
    setSchedule((current) => {
      const next = { pos: { ...current.pos }, storefront: { ...current.storefront } };
      if (enabled) next[channel][day] = next[channel][day]?.length ? next[channel][day] : [{ open: "09:00", close: "17:00" }];
      else delete next[channel][day];
      return next;
    });
  }

  async function saveWeekly() {
    setSaving(true); setError(null); setNotice(null);
    try {
      await saveBusinessHoursWeekly(schedule);
      setNotice("برنامه هفتگی ساعات کاری ذخیره شد.");
    } catch (cause) {
      setError(cause instanceof ApiError ? cause.message : "ذخیره ساعات کاری انجام نشد.");
    } finally { setSaving(false); }
  }

  async function addException() {
    setSaving(true); setError(null); setNotice(null);
    try {
      await saveBusinessHoursException({
        channel: exceptionChannel, date: exceptionDate, is_closed: exceptionClosed,
        windows: [], note: exceptionNote.trim() || undefined,
      });
      setNotice("استثنای تاریخ موردنظر ثبت شد.");
      setExceptionNote("");
      await load();
    } catch (cause) {
      setError(cause instanceof ApiError ? cause.message : "ثبت استثنای روز انجام نشد.");
    } finally { setSaving(false); }
  }

  async function applyOverride(state: "open" | "closed") {
    setSaving(true); setError(null); setNotice(null);
    try {
      await setBusinessHoursOverride({ channel: overrideChannel, state, duration_minutes: 60 });
      setNotice(state === "open" ? "کانال انتخاب‌شده برای ۶۰ دقیقه باز شد." : "کانال انتخاب‌شده برای ۶۰ دقیقه بسته شد.");
    } catch (cause) {
      setError(cause instanceof ApiError ? cause.message : "تغییر موقت ساعات کاری انجام نشد.");
    } finally { setSaving(false); }
  }

  return (
    <div className="page-stack business-settings">
      <div className="business-settings-heading">
        <div><span className="ui-eyebrow">BRANCH OPERATING HOURS</span><h1>ساعات کاری شعبه</h1><p>برنامه صندوق و فروشگاه اینترنتی مستقل از یکدیگر تنظیم می‌شوند.</p></div>
        <StatusBadge variant={error ? "danger" : notice ? "success" : "neutral"}>{loading ? "در حال دریافت" : saving ? "در حال ذخیره" : error ? "خطا" : notice ? "ذخیره شد" : "اتصال به سرور"}</StatusBadge>
      </div>
      {error ? <Notice variant="danger">{error}</Notice> : null}
      {notice ? <Notice variant="success">{notice}</Notice> : null}
      <Notice variant="info">روزهای هفته بر اساس تقویم ایران نمایش داده می‌شوند. روز بدون بازه زمانی بسته است. تغییرات برای شعبه فعال ذخیره می‌شوند.</Notice>

      {channels.map((channel) => (
        <Surface padding="md" className="business-settings-panel" key={channel.id}>
          <div className="business-settings-panel-heading"><span className="business-settings-icon">{channel.id === "pos" ? <Store size={17} /> : <Clock3 size={17} />}</span><div><h2>{channel.label}</h2><p>{channel.description}</p></div></div>
          <div className="business-hours-grid">
            {weekdays.map((day) => {
              const window = schedule[channel.id][day.iso]?.[0];
              return <div className="business-hours-day" key={day.iso}>
                <label className="business-hours-day-toggle"><input type="checkbox" checked={Boolean(window)} disabled={loading || saving} onChange={(event) => toggleDay(channel.id, day.iso, event.target.checked)} /><strong>{day.label}</strong></label>
                {window ? <div className="business-hours-time-fields">
                  <label>از <input type="time" value={window.open} disabled={loading || saving} onChange={(event) => updateWindow(channel.id, day.iso, "open", event.target.value)} /></label>
                  <label>تا <input type="time" value={window.close} disabled={loading || saving} onChange={(event) => updateWindow(channel.id, day.iso, "close", event.target.value)} /></label>
                </div> : <span className="business-hours-closed">تعطیل</span>}
              </div>;
            })}
          </div>
        </Surface>
      ))}

      <Surface padding="md" className="business-settings-panel">
        <div className="business-settings-panel-heading"><span className="business-settings-icon"><Clock3 size={17} /></span><div><h2>تعطیلی استثنایی</h2><p>برای تاریخ خاص، برنامه هفتگی همان کانال را نادیده بگیر.</p></div></div>
        <div className="business-hours-actions">
          <label>کانال<select value={exceptionChannel} onChange={(event) => setExceptionChannel(event.target.value as "pos" | "storefront")}><option value="storefront">فروشگاه اینترنتی</option><option value="pos">صندوق حضوری</option></select></label>
          <label>تاریخ<input type="date" value={exceptionDate} onChange={(event) => setExceptionDate(event.target.value)} /></label>
          <label>توضیح<input value={exceptionNote} maxLength={240} onChange={(event) => setExceptionNote(event.target.value)} placeholder="اختیاری" /></label>
          <label className="business-hours-check"><input type="checkbox" checked={exceptionClosed} onChange={(event) => setExceptionClosed(event.target.checked)} /> تعطیلی کامل در این تاریخ</label>
          <Button variant="secondary" disabled={saving || loading || !exceptionDate || !exceptionClosed} onClick={() => void addException()}><Save size={14} /> ثبت تعطیلی</Button>
        </div>
        <div className="business-hours-exceptions">
          {exceptions.slice(-8).reverse().map((item) => <div key={item.channel + item.date}><strong>{item.date}</strong><span>{item.channel === "pos" ? "صندوق حضوری" : "فروشگاه اینترنتی"}</span><StatusBadge variant={item.is_closed ? "warning" : "success"}>{item.is_closed ? "تعطیل" : "ساعت جایگزین"}</StatusBadge>{item.note ? <small>{item.note}</small> : null}</div>)}
          {!exceptions.length ? <span className="business-settings-hint">هنوز روز استثنایی ثبت نشده است.</span> : null}
        </div>
      </Surface>

      <Surface padding="md" className="business-settings-panel">
        <div className="business-settings-panel-heading"><span className="business-settings-icon"><RefreshCw size={17} /></span><div><h2>تغییر موقت وضعیت</h2><p>باز یا بسته‌کردن اضطراری کانال برای ۶۰ دقیقه</p></div></div>
        <div className="business-hours-actions">
          <label>کانال<select value={overrideChannel} onChange={(event) => setOverrideChannel(event.target.value as "pos" | "storefront")}><option value="storefront">فروشگاه اینترنتی</option><option value="pos">صندوق حضوری</option></select></label>
          <label>وضعیت<select value={overrideState} onChange={(event) => setOverrideState(event.target.value as "open" | "closed")}><option value="open">باز موقت</option><option value="closed">بسته موقت</option></select></label>
          <Button variant="secondary" disabled={saving || loading} onClick={() => void applyOverride(overrideState)}><RefreshCw size={14} /> اعمال برای ۶۰ دقیقه</Button>
        </div>
      </Surface>

      <div className="business-settings-footer">
        <span><Clock3 size={14} /> منطقه زمانی از تنظیمات شعبه/کسب‌وکار خوانده می‌شود.</span>
        <Button variant="ghost" disabled={loading || saving} onClick={() => void load()}><RefreshCw size={14} /> بازخوانی</Button>
        <Button variant="primary" disabled={loading || saving} onClick={() => void saveWeekly()}><Save size={14} /> ذخیره برنامه هفتگی</Button>
      </div>
    </div>
  );
}

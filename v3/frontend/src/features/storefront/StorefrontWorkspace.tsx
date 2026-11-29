import { useEffect, useState } from "react";
import { Globe2, RefreshCw, Save, ShieldCheck, Store } from "lucide-react";
import { Button, Notice, StatusBadge, Surface, TextField, SelectField } from "../../shared/ui";
import { ApiError, getStorefrontSettings, saveStorefrontSettings, verifyStorefrontDomain, type StorefrontDomainChallenge, type StorefrontSettings } from "../../shared/api/client";
import "./storefront.css";

export function StorefrontWorkspace() {
  const [settings, setSettings] = useState<StorefrontSettings | null>(null);
  const [branchId, setBranchId] = useState("");
  const [domain, setDomain] = useState("");
  const [challenge, setChallenge] = useState<StorefrontDomainChallenge | null>(null);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [verifying, setVerifying] = useState(false);
  const [error, setError] = useState("");
  const [message, setMessage] = useState("");

  async function load() {
    setLoading(true);
    setError("");
    try {
      const result = await getStorefrontSettings();
      setSettings(result);
      setBranchId(result.storefront?.branch_id ?? result.branches.find((item) => item.is_active)?.id ?? "");
      setDomain(result.storefront?.custom_domain ?? "");
      setChallenge(null);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "دریافت تنظیمات فروشگاه ناموفق بود.");
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => { void load(); }, []);

  async function save() {
    setSaving(true);
    setError("");
    setMessage("");
    setChallenge(null);
    try {
      const result = await saveStorefrontSettings({ branch_id: branchId, custom_domain: domain });
      setChallenge(result);
      setMessage("تنظیمات ذخیره شد. تا زمان تأیید DNS فروشگاه عمومی فعال نمی‌شود.");
      await load();
      setChallenge(result);
    } catch (reason) {
      setError(reason instanceof ApiError ? reason.message : reason instanceof Error ? reason.message : "ذخیره تنظیمات انجام نشد.");
    } finally {
      setSaving(false);
    }
  }

  async function verify() {
    setVerifying(true);
    setError("");
    setMessage("");
    try {
      await verifyStorefrontDomain();
      setMessage("مالکیت دامنه با رکورد DNS تأیید شد. فعال‌سازی نهایی فروشگاه پس از تکمیل اتصال عمومی و TLS انجام می‌شود.");
      await load();
    } catch (reason) {
      setError(reason instanceof ApiError ? reason.message : reason instanceof Error ? reason.message : "بررسی DNS انجام نشد.");
    } finally {
      setVerifying(false);
    }
  }

  const current = settings?.storefront;
  return (
    <div className="page-stack storefront-workspace">
      <div className="storefront-heading">
        <div><span className="ui-eyebrow">CUSTOMER DOMAIN</span><h1>فروشگاه آنلاین</h1><p>اتصال دامنه اختصاصی مشتری به یک شعبه ثابت</p></div>
        <StatusBadge variant={current?.domain_verified_at ? "success" : "warning"}>{current?.domain_verified_at ? "دامنه تأییدشده" : "راه‌اندازی نشده"}</StatusBadge>
      </div>
      <Notice variant="info">هر فروشگاه به یک شعبه ثابت متصل است. مشتری هنگام سفارش شعبه انتخاب نمی‌کند و سفارش‌ها به همان شعبه ارسال می‌شوند.</Notice>
      {error ? <Notice variant="danger">{error}</Notice> : null}
      {message ? <Notice variant="success">{message}</Notice> : null}
      <Surface padding="md" className="storefront-preview">
        <div className="business-settings-panel-heading"><span className="business-settings-icon"><Globe2 size={17} /></span><div><h2>دامنه اختصاصی فروشگاه</h2><p>دامنه‌ای که مالکیت آن را دارید وارد کنید؛ بدون https و مسیر</p></div></div>
        {loading ? <p>در حال دریافت تنظیمات...</p> : <>
          <TextField label="دامنه اختصاصی" value={domain} onChange={(event) => setDomain(event.target.value)} placeholder="shop.example.com" />
          <SelectField label="شعبه متصل به فروشگاه" value={branchId} onChange={(event) => setBranchId(event.target.value)} options={(settings?.branches ?? []).filter((item) => item.is_active).map((item) => ({ value: item.id, label: item.name + " · " + item.code }))} />
          {(settings?.branches.length ?? 0) === 0 ? <Notice variant="warning">برای تنظیم فروشگاه ابتدا یک شعبه فعال ایجاد کنید.</Notice> : null}
          <div className="storefront-settings-actions">
            <Button variant="primary" onClick={save} disabled={saving || !branchId || !domain.trim()}>{saving ? "در حال ذخیره..." : <><Save size={14} /> ذخیره دامنه و شعبه</>}</Button>
            <Button variant="secondary" onClick={() => void load()} disabled={loading}><RefreshCw size={14} /> تازه‌سازی</Button>
          </div>
        </>}
      </Surface>
      {current?.custom_domain ? <Surface padding="md" className="storefront-preview">
        <div className="business-settings-panel-heading"><span className="business-settings-icon"><ShieldCheck size={17} /></span><div><h2>وضعیت تأیید دامنه</h2><p>{current.custom_domain} · شعبه {current.branch_name}</p></div><StatusBadge variant={current.domain_verified_at ? "success" : "warning"}>{current.domain_verified_at ? "تأییدشده" : "در انتظار DNS"}</StatusBadge></div>
        {!current.domain_verified_at ? <><p className="storefront-verification-help">رکورد TXT زیر را در DNS دامنه ثبت کنید. پس از انتشار DNS، دکمه بررسی را بزنید.</p>
          {challenge ? <div className="storefront-dns-record"><small>نام رکورد TXT</small><code>{challenge.verification_record}</code><small>مقدار رکورد</small><code>{challenge.verification_value}</code></div> : <Notice variant="warning">برای مشاهده مقدار رکورد تأیید، دامنه را دوباره ذخیره کنید. مقدار توکن فقط هنگام ایجاد challenge نمایش داده می‌شود.</Notice>}
          <Button variant="secondary" onClick={verify} disabled={verifying}>{verifying ? "در حال بررسی DNS..." : <><ShieldCheck size={14} /> بررسی رکورد DNS</>}</Button>
        </> : <Notice variant="success">رکورد مالکیت دامنه تأیید شده است. اتصال عمومی دامنه و گواهی TLS هنوز باید در زیرساخت انتشار پیکربندی شوند.</Notice>}
      </Surface> : null}
      <Notice variant="warning">این بخش فعلاً مدیریت دامنه و اتصال شعبه را انجام می‌دهد. نمایش منوی عمومی، ثبت سفارش مهمان، پرداخت آنلاین، رهگیری سفارش و فعال‌سازی نهایی دامنه هنوز تکمیل نشده‌اند.</Notice>
    </div>
  );
}

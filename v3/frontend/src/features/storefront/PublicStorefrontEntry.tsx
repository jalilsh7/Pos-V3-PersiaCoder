import { useEffect, useMemo, useState } from "react";
import { AlertCircle, ImageOff, RefreshCw, Store } from "lucide-react";
import { ApiError, getPublicStorefrontCatalog, type PublicStorefrontCatalog } from "../../shared/api/client";
import "./public-storefront.css";

function formatPrice(value: number): string {
  return new Intl.NumberFormat("fa-IR").format(value) + " تومان";
}

function formatPriceDelta(value: number): string {
  if (value === 0) return "بدون تغییر قیمت";
  return `${value > 0 ? "+" : "−"}${formatPrice(Math.abs(value))}`;
}

function PublicMenu({ catalog }: { catalog: PublicStorefrontCatalog }) {
  const [activeCategory, setActiveCategory] = useState("all");
  const [search, setSearch] = useState("");
  const visibleProducts = useMemo(() => {
    const selectedCategoryIds = new Set<string>();
    if (activeCategory !== "all") {
      selectedCategoryIds.add(activeCategory);
      let changed = true;
      while (changed) {
        changed = false;
        for (const category of catalog.categories) {
          if (category.parent_id && selectedCategoryIds.has(category.parent_id) && !selectedCategoryIds.has(category.id)) {
            selectedCategoryIds.add(category.id);
            changed = true;
          }
        }
      }
    }
    const normalizedSearch = search.trim().toLocaleLowerCase("fa-IR");
    return catalog.products.filter((product) => {
      const categoryMatches = activeCategory === "all" || (product.category_id !== null && selectedCategoryIds.has(product.category_id));
      const searchMatches = product.name.toLocaleLowerCase("fa-IR").includes(normalizedSearch);
      return categoryMatches && searchMatches;
    });
  }, [catalog.products, catalog.categories, activeCategory, search]);

  return (
    <main className="public-storefront" dir="rtl">
      <header className="public-storefront__header">
        <a className="public-storefront__brand" href="/" aria-label="صفحه اصلی فروشگاه">
          <span className="public-storefront__brand-mark"><Store size={22} /></span>
          <span><strong>منوی آنلاین</strong><small>Powered by PersiaCoder.ir</small></span>
        </a>
        <span className="public-storefront__branch">{catalog.storefront.branch_name}</span>
      </header>

      <section className="public-storefront__hero">
        <span className="public-storefront__eyebrow">منوی رسمی فروشگاه</span>
        <h1>با انتخابی تازه، حال خوب بسازید</h1>
        <p>محصولات و گزینه‌های قابل ارائه در این شعبه</p>
      </section>

      <section className="public-storefront__catalog" aria-label="فهرست محصولات">
        <div className="public-storefront__toolbar">
          <div className="public-storefront__categories" role="group" aria-label="دسته‌بندی محصولات">
            <button type="button" className={activeCategory === "all" ? "active" : ""} onClick={() => setActiveCategory("all")}>همه</button>
            {catalog.categories.map((category) => (
              <button type="button" key={category.id} className={activeCategory === category.id ? "active" : ""} onClick={() => setActiveCategory(category.id)}>
                {category.name}
              </button>
            ))}
          </div>
          <label className="public-storefront__search">
            <span className="sr-only">جست‌وجوی محصول</span>
            <input value={search} onChange={(event) => setSearch(event.target.value)} placeholder="جست‌وجوی محصول..." />
          </label>
        </div>

        {visibleProducts.length === 0 ? (
          <div className="public-storefront__empty"><ImageOff size={25} /><strong>محصولی پیدا نشد</strong><span>عبارت جست‌وجو یا دسته‌بندی را تغییر دهید.</span></div>
        ) : (
          <div className="public-storefront__grid">
            {visibleProducts.map((product) => (
              <article className="public-product-card" key={product.id}>
                <div className="public-product-card__image">
                  {product.image_url ? <img src={product.image_url} alt={product.name} loading="lazy" /> : <div className="public-product-card__placeholder"><Store size={26} /></div>}
                </div>
                <div className="public-product-card__body">
                  <h2>{product.name}</h2>
                  <p>{product.variants.length ? `${product.variants.length.toLocaleString("fa-IR")} تنوع` : "محصول اصلی"}</p>
                  <div className="public-product-card__footer">
                    <strong>قیمت پایه: {formatPrice(product.base_price_amount)}</strong>
                    {product.variants.length > 0 || product.option_groups.length > 0 ? (
                      <details className="public-product-card__details">
                        <summary>مشاهده تنوع‌ها و افزودنی‌ها</summary>
                        {product.variants.length > 0 ? (
                          <section>
                            <strong>تنوع‌ها</strong>
                            <ul>
                              {product.variants.map((variant) => (
                                <li key={variant.id}><span>{variant.name}</span><span>{formatPriceDelta(variant.price_delta_amount)}</span></li>
                              ))}
                            </ul>
                          </section>
                        ) : null}
                        {product.option_groups.map((group) => (
                          <section key={group.id}>
                            <strong>{group.name}{group.is_required ? " (الزامی)" : ""}</strong>
                            <ul>
                              {group.options.map((option) => (
                                <li key={option.id}><span>{option.name}</span><span>{formatPriceDelta(option.price_delta_amount)}</span></li>
                              ))}
                            </ul>
                          </section>
                        ))}
                      </details>
                    ) : null}
                  </div>
                </div>
              </article>
            ))}
          </div>
        )}
      </section>

      <div className="public-storefront__notice" role="status">
        نمایش منو فعال است؛ ثبت سفارش آنلاین تا تکمیل و فعال‌سازی امن checkout در دسترس قرار نمی‌گیرد.
      </div>
      <footer className="public-storefront__footer">Powered by PersiaCoder.ir</footer>
    </main>
  );
}

export function PublicStorefrontEntry({ onAdminFallback }: { onAdminFallback: () => void }) {
  const [catalog, setCatalog] = useState<PublicStorefrontCatalog | null>(null);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(true);

  async function load() {
    setLoading(true);
    setError("");
    try {
      setCatalog(await getPublicStorefrontCatalog());
    } catch (reason) {
      if (reason instanceof ApiError && reason.status === 404) {
        onAdminFallback();
        return;
      }
      setError(reason instanceof Error ? reason.message : "دریافت منوی فروشگاه ناموفق بود.");
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => { void load(); }, []);

  if (catalog) return <PublicMenu catalog={catalog} />;
  if (loading) return <main className="public-storefront public-storefront--state" dir="rtl"><span className="public-storefront__brand-mark"><Store size={22} /></span><strong>در حال دریافت منوی فروشگاه...</strong></main>;
  return (
    <main className="public-storefront public-storefront--state" dir="rtl">
      <AlertCircle size={28} />
      <strong>اتصال به منوی فروشگاه برقرار نشد</strong>
      <p>{error}</p>
      <div className="public-storefront__state-actions">
        <button type="button" onClick={() => void load()}><RefreshCw size={15} /> تلاش دوباره</button>
      </div>
      <footer className="public-storefront__footer">Powered by PersiaCoder.ir</footer>
    </main>
  );
}

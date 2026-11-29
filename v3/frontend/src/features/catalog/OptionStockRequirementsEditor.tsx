import { useEffect, useState } from "react";
import { Plus, Save, Trash2 } from "lucide-react";
import {
  getInventoryStockItems, getOptionStockRequirements, saveOptionStockRequirements,
  type InventoryStockItem, type OptionStockRequirement,
} from "../../shared/api/client";
import { Button, SelectField, TextField } from "../../shared/ui";

type Draft = { stock_item_id: string; quantity: string; waste_percent: string };

export function OptionStockRequirementsEditor({ optionId }: { optionId: string }) {
  const [items,setItems]=useState<InventoryStockItem[]>([]);
  const [drafts,setDrafts]=useState<Draft[]>([]);
  const [loading,setLoading]=useState(true);
  const [saving,setSaving]=useState(false);
  const [message,setMessage]=useState<string|null>(null);
  const [error,setError]=useState<string|null>(null);

  useEffect(()=>{
    let active=true;
    setLoading(true);
    Promise.all([getInventoryStockItems(),getOptionStockRequirements(optionId)]).then(([stock,requirements])=>{
      if(!active)return;
      setItems(stock);
      setDrafts(requirements.filter(x=>x.is_active).map(x=>({
        stock_item_id:x.stock_item_id,quantity:x.quantity,waste_percent:x.waste_percent,
      })));
    }).catch(e=>{if(active)setError(e instanceof Error?e.message:"خطا در دریافت مواد اولیه");})
      .finally(()=>{if(active)setLoading(false);});
    return ()=>{active=false;};
  },[optionId]);

  const used=new Set(drafts.map(x=>x.stock_item_id));
  const available=items.filter(x=>!used.has(x.id));
  const update=(index:number,patch:Partial<Draft>)=>setDrafts(current=>current.map((x,i)=>i===index?{...x,...patch}:x));
  const save=async()=>{
    setSaving(true);setError(null);setMessage(null);
    try{
      const normalized=drafts.map(x=>({...x,quantity:x.quantity.replace(/[۰-۹]/g,d=>String("۰۱۲۳۴۵۶۷۸۹".indexOf(d))).replace(/٫/g,"."),waste_percent:x.waste_percent.replace(/[۰-۹]/g,d=>String("۰۱۲۳۴۵۶۷۸۹".indexOf(d))).replace(/٫/g,".")}));
      await saveOptionStockRequirements(optionId,normalized);
      setMessage("مصرف مواد اولیه ذخیره شد.");
    }catch(e){setError(e instanceof Error?e.message:"ذخیره‌سازی ناموفق بود");}
    finally{setSaving(false);}
  };

  return <section className="option-stock-editor">
    <div className="option-stock-heading"><strong>مصرف مواد اولیه این افزودنی</strong><small>مقدار برای هر بار انتخاب افزودنی، بر حسب واحد پایه</small></div>
    {loading?<small>در حال دریافت اطلاعات...</small>:<>
      {drafts.map((row,index)=>{
        const item=items.find(x=>x.id===row.stock_item_id);
        return <div className="option-stock-row" key={row.stock_item_id}>
          <div className="option-stock-name"><b>{item?.name??"ماده اولیه"}</b><small>{item?.base_unit.name??""}</small></div>
          <TextField label="مقدار مصرف" value={row.quantity} onChange={e=>update(index,{quantity:e.target.value})}/>
          <TextField label="ضایعات ٪" value={row.waste_percent} onChange={e=>update(index,{waste_percent:e.target.value})}/>
          <button type="button" className="option-stock-remove" onClick={()=>setDrafts(current=>current.filter((_,i)=>i!==index))} aria-label="حذف ماده اولیه"><Trash2 size={15}/></button>
        </div>;
      })}
      <div className="option-stock-add">
        <SelectField label="افزودن ماده اولیه" value="" onChange={e=>{if(e.target.value)setDrafts(current=>[...current,{stock_item_id:e.target.value,quantity:"1",waste_percent:"0"}]);}} options={[{value:"",label:"انتخاب ماده اولیه"},...available.map(x=>({value:x.id,label:`${x.name} · ${x.base_unit.name}`}))]}/>
        <Button size="sm" variant="secondary" disabled={!available.length} onClick={()=>{const next=available[0];if(next)setDrafts(current=>[...current,{stock_item_id:next.id,quantity:"1",waste_percent:"0"}]);}}><Plus size={14}/> افزودن سریع</Button>
      </div>
      <div className="option-stock-actions"><Button size="sm" variant="primary" disabled={saving} onClick={()=>void save()}><Save size={14}/>{saving?"در حال ذخیره...":"ذخیره مصرف مواد"}</Button>{message?<small className="option-stock-success">{message}</small>:null}{error?<small className="option-stock-error">{error}</small>:null}</div>
    </>}
  </section>;
}

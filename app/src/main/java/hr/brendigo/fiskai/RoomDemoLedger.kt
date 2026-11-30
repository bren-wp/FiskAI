package hr.brendigo.fiskai

import android.content.Context
import hr.brendigo.fiskai.room.FiscalDocument
import hr.brendigo.fiskai.room.FiscalRoomDatabase
import java.util.Calendar
import java.util.TimeZone
import java.util.UUID

/** Active local DEMO numbering. Migration and backup use the same physical database. */
internal class RoomDemoLedger(
    private val context:Context,
    private val db:RecordDatabase=RecordDatabase.shared(context),
    private val room:FiscalRoomDatabase=FiscalRoomDatabase.shared(context),
    private val previousName:String?=FiscalCutover.PREVIOUS_DB
) {
    private val secure=SecureRecords(context,"fiskai_demo_receipts",db)
    private fun ready()=FiscalCutover.ensure(context,db,previousName)
    private val dao get()=room.queue()
    fun freeze(draft:Draft,business:BusinessProfile,setup:FiscalSetup,register:Register,operator:Operator):Long=SecureRecords.withRecordLock {
        ready()
        require(draft.kind=="Račun"&&draft.lines.isNotEmpty()&&validOib(business.oib))
        require(register in setup.registers&&operator in setup.operators&&setup.premises.any{it.code==register.premise})
        val now=System.currentTimeMillis()
        val year=Calendar.getInstance(TimeZone.getTimeZone("Europe/Zagreb")).apply{timeInMillis=now}.get(Calendar.YEAR)
        dao.issueLocal(draft.id,year,register.premise,register.number,0,now){number->
            val id=UUID.randomUUID().toString()
            val plain=demoSnapshot(draft,business,register,operator,now).put("number",number).put("year",year).toString()
            FiscalDocument().apply {
                this.id=id;draftId=draft.id;this.year=year;premise=register.premise;registerNo=register.number
                this.number=number;created=now;payload=secure.sealSnapshot(id,plain);digest=FiscalCutover.digest(plain)
            }
        }.number
    }
    /** Atomic local DEMO checkout. No receipt payment, fiscal transport, or real-stock authorization. */
    fun checkout(id:String,customer:Contact,items:List<Pair<Product,java.math.BigDecimal>>,business:BusinessProfile,
        setup:FiscalSetup,register:Register,operator:Operator):Long=SecureRecords.withRecordLock {
        check(BuildConfig.DEMO_MODE)
        require(UUID.fromString(id).toString()==id&&validOib(business.oib)&&!customer.supplier)
        require(items.size in 1..100&&items.map{it.first.id}.distinct().size==items.size)
        require(register in setup.registers&&operator in setup.operators&&setup.premises.any{it.code==register.premise})
        for((p,q) in items){
            require(!p.archived&&UUID.fromString(p.id).toString()==p.id&&StockQuantity.encode(q)>0&&p.price.signum()>=0&&p.vat.signum()>=0)
        }
        val ordered=items.sortedBy{it.first.id}
        val draft=Draft(id=id,kind="Račun",customer=customer.name,oib=customer.oib,
            lines=ordered.map{(p,q)->Line(p.name,q,p.price,p.vat,p.kpd,p.unitCode)})
        require(draft.total.signum()>0)
        val goods=ordered.filter{!it.first.service}
        val stock=org.json.JSONArray().apply{goods.forEach{(p,q)->put(org.json.JSONObject().put("productId",p.id).put("quantity",StockQuantity.encode(q)))}}
        val now=System.currentTimeMillis()
        val year=Calendar.getInstance(TimeZone.getTimeZone("Europe/Zagreb")).apply{timeInMillis=now}.get(Calendar.YEAR)
        ready()
        val sql=db.writableDatabase
        sql.beginTransaction()
        try{
            check(FiscalCutover.active(sql))
            val old=sql.rawQuery("SELECT id,number,created,year,premise,registerNo,payload,digest FROM fiscal_document WHERE draftId=?",arrayOf(id)).use{c->
                if(!c.moveToFirst())null else {
                    val document=c.getString(0);val number=c.getLong(1);val time=c.getLong(2);val oldYear=c.getInt(3)
                    require(c.getString(4)==register.premise&&c.getString(5)==register.number)
                    val plain=secure.openSnapshot(document,c.getString(6));require(FiscalCutover.digest(plain)==c.getString(7))
                    val expected=demoSnapshot(draft,business,register,operator,time).put("number",number).put("year",oldYear).put("posStock",stock)
                    require(plain==expected.toString()){"Conflicting checkout identity"}
                    require(sql.rawQuery("SELECT 1 FROM fiscal_outbox WHERE documentId=?",arrayOf(document)).use{it.moveToFirst()})
                    val stockSecure=SecureRecords(context,"fiskai_stock",db)
                    for((product,q) in goods){
                        val event=Inventory.posEventId(document,product.id)
                        sql.rawQuery("SELECT product_id,delta,created,payload FROM stock_event WHERE id=?",arrayOf(event)).use{r->
                            require(r.moveToFirst()&&r.getString(0)==product.id&&r.getLong(1)==-StockQuantity.encode(q)&&r.getLong(2)==time)
                            val p=org.json.JSONObject(stockSecure.openSnapshot(event,r.getString(3)))
                            require(p.getString("reason")=="DEMO POS "+document)
                        }
                    }
                    Inventory(context,db).verified(sql);number
                }
            }
            if(old!=null){sql.setTransactionSuccessful();return@withRecordLock old}
            require(FiscalCutover.count(sql,"fiscal_document")==FiscalCutover.count(sql,"fiscal_outbox"))
            val last=sql.rawQuery("SELECT COALESCE(MAX(number),0) FROM fiscal_document WHERE year=? AND premise=? AND registerNo=?",
                arrayOf(year.toString(),register.premise,register.number)).use{it.moveToFirst();it.getLong(0)}
            require(last in 0L..999999998L)
            val number=last+1
            val document=UUID.randomUUID().toString()
            val plain=demoSnapshot(draft,business,register,operator,now).put("number",number).put("year",year).put("posStock",stock).toString()
            sql.insertOrThrow("fiscal_document",null,android.content.ContentValues().apply{
                put("id",document);put("draftId",id);put("year",year);put("premise",register.premise);put("registerNo",register.number)
                put("number",number);put("created",now);put("payload",secure.sealSnapshot(document,plain));put("digest",FiscalCutover.digest(plain))
            })
            sql.insertOrThrow("fiscal_outbox",null,android.content.ContentValues().apply{
                put("documentId",document);put("state","QUEUED");put("created",now);put("updated",now)
            })
            Inventory(context,db).settlePos(sql,document,now,goods)
            sql.setTransactionSuccessful();number
        }finally{sql.endTransaction()}
    }
    fun history():List<DemoReceipt> = SecureRecords.withRecordLock {
        ready()
        dao.history().map{DemoReceipt(it.id,it.draftId,it.year,it.premise,it.registerNo,it.number,it.created,it.payload)}
    }
    fun accounting(owner:String,period:AccountingOverview.Period):RoomAccountingJournal.Report=SecureRecords.withRecordLock {
        ready()
        val sql=db.writableDatabase
        sql.beginTransaction()
        try{
            val result=RoomAccountingJournal.readSettlement(context,db,sql,secure,owner,period)
            sql.setTransactionSuccessful();result
        }finally{sql.endTransaction()}
    }
    fun total(row:DemoReceipt):String=DemoLedger(context,db).total(row)
    fun status(id:String):String?=SecureRecords.withRecordLock{ready();dao.entry(id)?.state}
}

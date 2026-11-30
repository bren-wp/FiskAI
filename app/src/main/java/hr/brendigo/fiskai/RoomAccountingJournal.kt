package hr.brendigo.fiskai

import hr.brendigo.fiskai.room.FiscalRoomDatabase
import hr.brendigo.fiskai.room.FiscalDocument
import android.content.Context
import android.database.sqlite.SQLiteDatabase
import org.json.JSONObject
import java.math.BigDecimal
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale
import java.util.TimeZone
import java.util.UUID
import java.util.concurrent.Callable

/** A reproducible read-only report over authenticated local DEMO documents.
 * Never interprets a queued document as a real fiscal confirmation or payment. */
internal object RoomAccountingJournal {
    data class Vat(val rate:String,val net:Long,val tax:Long)
    data class Account(val code:String,val debit:Long,val credit:Long)
    data class Posting(val accounts:List<Account>,val debit:Long,val credit:Long,
        val allocated:Long,val payments:Int,val openingReceivable:Long,val closingReceivable:Long)
    data class Report(val documents:Int,val net:Long,val tax:Long,val gross:Long,val rates:List<Vat>,val posting:Posting?=null)
    private data class Document(val row:FiscalDocument,val state:String)
    private fun decimal(value:String):BigDecimal {
        require(value.matches(Regex("[0-9]{1,14}(\\.[0-9]{1,12})?")))
        return value.toBigDecimal()
    }
    private fun cents(value:BigDecimal):Long=value.movePointRight(2).longValueExact()
    private fun sum(a:Long,b:Long)=Math.addExact(a,b)

    fun read(room:FiscalRoomDatabase,secure:SecureRecords,owner:String,period:AccountingOverview.Period):Report {
        require(validOib(owner))
        return room.runInTransaction(Callable {
            val dao=room.queue()
            val docs=dao.accountingDocuments()
            require(docs.size<=20000&&dao.accountingQueueCount()==docs.size.toLong()){"Incomplete fiscal document store"}
            project(docs.map{Document(it,requireNotNull(dao.entry(it.id)).state)},secure,owner,period,emptyList())
        })
    }

    /** Source documents, payment allocations and receipt evidence are read under one physical SQLite transaction. */
    fun readSettlement(context:Context,db:RecordDatabase,sql:SQLiteDatabase,secure:SecureRecords,owner:String,
        period:AccountingOverview.Period):Report {
        require(validOib(owner)&&sql.inTransaction()&&FiscalCutover.active(sql)&&BuildConfig.DEMO_MODE)
        val docs=mutableListOf<Document>()
        sql.rawQuery("SELECT d.id,d.draftId,d.year,d.premise,d.registerNo,d.number,d.created,d.payload,d.digest,q.state FROM fiscal_document d JOIN fiscal_outbox q ON q.documentId=d.id ORDER BY d.year,d.premise,d.registerNo,d.number",null).use{c->
            while(c.moveToNext()){
                require(docs.size<20000)
                val d=FiscalDocument().apply{
                    id=c.getString(0);draftId=c.getString(1);year=c.getInt(2);premise=c.getString(3);registerNo=c.getString(4)
                    number=c.getLong(5);created=c.getLong(6);payload=c.getString(7);digest=c.getString(8)
                }
                docs.add(Document(d,c.getString(9)))
            }
        }
        require(docs.size.toLong()==FiscalCutover.count(sql,"fiscal_document")&&docs.size.toLong()==FiscalCutover.count(sql,"fiscal_outbox"))
        FiscalCutover.verifyPosLinks(context,db,sql)
        val (bank,events)=ReceiptStore.export(context,db,sql)
        val receipts=ReceiptStore.validate(bank,events).receipts.associateBy{it.id}
        val prepared=PaymentPreparationStore.export(context,db,sql)
        val payments=List(prepared.length()){i->
            val row=prepared.getJSONObject(i)
            val receipt=requireNotNull(receipts[row.getString("receiptId")])
            require(receipt.date==row.getString("eventDate")&&receipt.cents==row.getLong("amountCents"))
            receipt
        }
        return project(docs,secure,owner,period,payments)
    }

    private fun project(docs:List<Document>,secure:SecureRecords,owner:String,period:AccountingOverview.Period,
        payments:List<ReceiptEvidence>):Report {
            val format=SimpleDateFormat("yyyy-MM-dd",Locale.ROOT).apply{timeZone=TimeZone.getTimeZone("Europe/Zagreb")}
            val groups=sortedMapOf<BigDecimal,Pair<Long,Long>>()
            val numbers=mutableMapOf<Triple<Int,String,String>,Long>()
            var count=0;var net=0L;var tax=0L;var openingSales=0L
            for(document in docs) {
                val d=document.row
                require(UUID.fromString(d.id).toString()==d.id&&UUID.fromString(d.draftId).toString()==d.draftId&&d.created>0)
                val plain=secure.openSnapshot(d.id,d.payload)
                require(FiscalCutover.digest(plain)==d.digest)
                val p=JSONObject(plain)
                val date=format.format(Date(d.created))
                require(p.getString("environment")=="DEMO"&&p.getString("draft")==d.draftId&&
                    p.getString("premise")==d.premise&&p.getString("register")==d.registerNo&&p.getLong("created")==d.created&&date.take(4).toInt()==d.year)
                if(p.has("number")||p.has("year"))require(p.getLong("number")==d.number&&p.getInt("year")==d.year)
                else require(document.state=="ARCHIVED")
                val scope=Triple(d.year,d.premise,d.registerNo)
                require(d.number==Math.addExact(numbers[scope]?:0L,1L))
                numbers[scope]=d.number
                val seller=p.getString("sellerOib");require(validOib(seller))
                val include=seller==owner&&period.includes(date)
                val lines=p.getJSONArray("lines")
                require(lines.length() in 1..1000)
                var total=0L
                for(i in 0 until lines.length()){
                    val row=lines.getJSONObject(i)
                    val rate=decimal(row.getString("vatRate"))
                    val line=Line(row.getString("description"),decimal(row.getString("quantity")),decimal(row.getString("unitPrice")),rate)
                    val base=cents(line.net);val amount=cents(line.vat)
                    require(cents(decimal(row.getString("net")))==base&&cents(decimal(row.getString("vat")))==amount&&
                        cents(decimal(row.getString("total")))==sum(base,amount))
                    total=sum(total,sum(base,amount))
                    if(include){
                        net=sum(net,base);tax=sum(tax,amount)
                        val key=rate.stripTrailingZeros();val prior=groups[key]?:Pair(0L,0L)
                        groups[key]=Pair(sum(prior.first,base),sum(prior.second,amount))
                    }
                }
                require(cents(decimal(p.getString("total")))==total)
                if(include)count++
                if(seller==owner&&date<period.from)openingSales=sum(openingSales,total)
            }
            val gross=sum(net,tax)
            var openingPaid=0L;var cash=0L;var bank=0L;var paymentCount=0
            require(payments.map{it.id}.distinct().size==payments.size)
            for(receipt in payments){
                if(receipt.owner!=owner)continue
                require(receipt.cents>0)
                if(receipt.date<period.from)openingPaid=sum(openingPaid,receipt.cents)
                else if(period.includes(receipt.date)){
                    when(receipt.method){
                        "CASH"->cash=sum(cash,receipt.cents)
                        "BANK"->bank=sum(bank,receipt.cents)
                        else->error("Unsupported settlement method")
                    }
                    paymentCount++
                }
            }
            val allocated=sum(cash,bank)
            val opening=Math.subtractExact(openingSales,openingPaid)
            val closing=Math.subtractExact(sum(opening,gross),allocated)
            require(opening>=0&&closing>=0)
            val accounts=listOf(Account("RECEIVABLE",gross,allocated),Account("NET_SALES",0,net),
                Account("OUTPUT_VAT",0,tax),Account("CASH",cash,0),Account("BANK",bank,0))
            val debit=accounts.fold(0L){a,row->sum(a,row.debit)}
            val credit=accounts.fold(0L){a,row->sum(a,row.credit)}
            check(debit==credit)
            return Report(count,net,tax,gross,groups.map{(rate,value)->Vat(rate.toPlainString(),value.first,value.second)},
                Posting(accounts,debit,credit,allocated,paymentCount,opening,closing))
    }
}

package hr.brendigo.fiskai

import hr.brendigo.fiskai.room.FiscalRoomDatabase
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
    data class Report(val documents:Int,val net:Long,val tax:Long,val gross:Long,val rates:List<Vat>)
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
            val format=SimpleDateFormat("yyyy-MM-dd",Locale.ROOT).apply{timeZone=TimeZone.getTimeZone("Europe/Zagreb")}
            val groups=sortedMapOf<BigDecimal,Pair<Long,Long>>()
            val numbers=mutableMapOf<Triple<Int,String,String>,Long>()
            var count=0;var net=0L;var tax=0L
            for(d in docs) {
                require(UUID.fromString(d.id).toString()==d.id&&UUID.fromString(d.draftId).toString()==d.draftId&&d.created>0)
                val queue=requireNotNull(dao.entry(d.id))
                val plain=secure.openSnapshot(d.id,d.payload)
                require(FiscalCutover.digest(plain)==d.digest)
                val p=JSONObject(plain)
                val date=format.format(Date(d.created))
                require(p.getString("environment")=="DEMO"&&p.getString("draft")==d.draftId&&
                    p.getString("premise")==d.premise&&p.getString("register")==d.registerNo&&p.getLong("created")==d.created&&date.take(4).toInt()==d.year)
                if(p.has("number")||p.has("year"))require(p.getLong("number")==d.number&&p.getInt("year")==d.year)
                else require(queue.state=="ARCHIVED")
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
            }
            Report(count,net,tax,sum(net,tax),groups.map{(rate,value)->Vat(rate.toPlainString(),value.first,value.second)})
        })
    }
}

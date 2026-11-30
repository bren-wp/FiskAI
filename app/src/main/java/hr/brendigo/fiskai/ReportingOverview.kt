package hr.brendigo.fiskai

import org.json.JSONObject
import java.util.UUID

/** Aggregates only verified payment preparations; never creates submission status. */
internal object ReportingOverview {
    data class Month(val deadline:String,val count:Int,val cents:Long)
    data class Rejection(val number:String,val date:String,val nominalDeadline:String?)
    data class Report(val payments:Int,val totalCents:Long,val pastDue:Int,val rejected:Int,val months:List<Month>,
        val rejections:List<Rejection>)
    fun build(owner:String,today:String,events:List<JSONObject>,invoices:List<IncomingInvoice>):Report {
        require(validOib(owner));ReceiptRules.date(today)
        require(events.size<=ReceiptRules.MAX_ROWS&&invoices.size<=1000)
        val seen=mutableSetOf<String>();val receipts=mutableSetOf<String>()
        val months=sortedMapOf<String,Pair<Int,Long>>()
        var total=0L;var past=0
        for(event in events){
            val id=event.getString("eventId")
            require(UUID.fromString(id).toString()==id&&seen.add(id))
            val receipt=event.getString("receiptId")
            require(receipt.matches(Regex("[0-9a-f]{64}"))&&receipts.add(receipt))
            require(event.getString("environment")=="DEMO"&&event.getString("kind")=="DEMO_PAYMENT_PREPARATION")
            val date=ReceiptRules.date(event.getString("eventDate"))
            val deadline=ReceiptRules.date(event.getString("deadlineDate"))
            require(deadline==FiscalReportingRules.nominalMonthlyV1(date).date)
            val cents=event.get("amountCents")
            require(cents is Int||cents is Long)
            val amount=(cents as Number).toLong();require(amount>0)
            total=Math.addExact(total,amount)
            if(deadline<today)past++
            val previous=months[deadline]?:Pair(0,0L)
            months[deadline]=Pair(previous.first+1,Math.addExact(previous.second,amount))
        }
        val own=invoices.filter{it.buyerOib==owner}
        require(own.map{it.key}.distinct().size==own.size)
        val rejected=own.filter{it.status=="REJECTED"}
        val evidence=rejected.mapNotNull{invoice->invoice.rejection?.let{
            it.validate(invoice.date)
            Rejection(invoice.number,it.date,FiscalReportingRules.deadline(FiscalReportingRules.Event.REJECTION,it.date).date)
        }}.sortedWith(compareBy<Rejection>{it.date}.thenBy{it.number})
        return Report(events.size,total,past,rejected.size,months.map{(date,value)->Month(date,value.first,value.second)},evidence)
    }
}

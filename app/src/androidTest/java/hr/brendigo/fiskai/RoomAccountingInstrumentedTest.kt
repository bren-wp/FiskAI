package hr.brendigo.fiskai

import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import hr.brendigo.fiskai.room.FiscalDocument
import hr.brendigo.fiskai.room.FiscalRoomDatabase
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.*
import org.junit.Test
import org.junit.runner.RunWith
import java.text.SimpleDateFormat
import java.util.Locale
import java.util.TimeZone
import java.util.UUID

@RunWith(AndroidJUnit4::class)
class RoomAccountingInstrumentedTest {
    @Test fun authenticatedTotalsAndTamperedEvidenceRejection(){
        val context=InstrumentationRegistry.getInstrumentation().targetContext
        val name="accounting-"+UUID.randomUUID()+".db"
        val keys="accounting-keys-"+UUID.randomUUID()+".db"
        val room=FiscalRoomDatabase.open(context,name)
        val db=RecordDatabase(context,keys)
        val secure=SecureRecords(context,"fiskai_demo_receipts",db)
        val owner="12345678903"
        val time=SimpleDateFormat("yyyy-MM-dd",Locale.ROOT).apply{timeZone=TimeZone.getTimeZone("Europe/Zagreb")}.parse("2026-11-30")!!.time
        fun issue(invalid:Boolean){
            val draft=UUID.randomUUID().toString()
            room.queue().issueLocal(draft,2026,"PP1","1",0,time){number->
                val id=UUID.randomUUID().toString()
                val line=JSONObject().put("description","Test").put("quantity","2").put("unitPrice","5.00")
                    .put("vatRate","25").put("net","10.00").put("vat","2.50").put("total","12.50")
                val plain=JSONObject().put("environment","DEMO").put("draft",draft).put("created",time)
                    .put("sellerOib",owner).put("premise","PP1").put("register","1").put("number",number).put("year",2026)
                    .put("total","12.50").put("lines",JSONArray().put(line)).toString()
                FiscalDocument().apply {
                    this.id=id;draftId=draft;year=2026;premise="PP1";registerNo="1";this.number=number
                    created=time;payload=secure.sealSnapshot(id,plain)
                    digest=if(invalid)"0".repeat(64) else FiscalCutover.digest(plain)
                }
            }
        }
        try {
            issue(false)
            val period=AccountingOverview.Period("2026-11-01","2026-11-30")
            val result=RoomAccountingJournal.read(room,secure,owner,period)
            assertEquals(1,result.documents);assertEquals(1000L,result.net);assertEquals(250L,result.tax);assertEquals(1250L,result.gross)
            assertEquals(listOf(RoomAccountingJournal.Vat("25",1000,250)),result.rates)
            assertEquals(0,RoomAccountingJournal.read(room,secure,owner,AccountingOverview.Period("2026-10-01","2026-10-31")).documents)
            issue(true)
            assertTrue(runCatching{RoomAccountingJournal.read(room,secure,owner,period)}.isFailure)
        }finally{
            room.close();db.close();context.deleteDatabase(name);context.deleteDatabase(keys)
        }
    }
}

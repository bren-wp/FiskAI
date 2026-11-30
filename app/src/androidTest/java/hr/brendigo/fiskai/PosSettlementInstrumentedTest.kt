package hr.brendigo.fiskai

import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import hr.brendigo.fiskai.room.FiscalRoomDatabase
import org.junit.Assert.*
import org.junit.Test
import org.junit.runner.RunWith
import java.math.BigDecimal
import java.util.UUID

@RunWith(AndroidJUnit4::class)
class PosSettlementInstrumentedTest {
    @Test fun checkoutRollsBackDocumentAndStockTogetherAndRestoresLinks(){
        if(!BuildConfig.DEMO_MODE)return
        val ctx=InstrumentationRegistry.getInstrumentation().targetContext
        val name="pos-checkout-"+UUID.randomUUID()+".db"
        val targetName="pos-restore-"+UUID.randomUUID()+".db"
        val db=RecordDatabase(ctx,name);val target=RecordDatabase(ctx,targetName)
        val room=FiscalRoomDatabase.open(ctx,name)
        try{
            val a=Product(name="A",code="A",price=BigDecimal("10.00"),vat=BigDecimal("25"),service=false)
            val b=a.copy(id=UUID.randomUUID().toString(),name="B",code="B")
            val inventory=Inventory(ctx,db)
            inventory.post(UUID.randomUUID().toString(),a,BigDecimal("2"),true,"Test")
            val business=BusinessProfile(name="DEMO",oib="12345678903",address="Test",city="Test",vatRegistered=true)
            val customer=Contact(name="Test",oib="00000000001",email="",supplier=false)
            val r=Register("P1","1","Test");val o=Operator("OP1","Test","12345678903")
            val setup=FiscalSetup(listOf(Premise("P1","Test","Test")),listOf(r),listOf(o))
            val ledger=RoomDemoLedger(ctx,db,room,null)
            val id=UUID.randomUUID().toString()
            assertTrue(runCatching{ledger.checkout(id,customer,listOf(a to BigDecimal.ONE,b to BigDecimal.ONE),business,setup,r,o)}.isFailure)
            assertEquals(0L,FiscalCutover.count(db.readableDatabase,"fiscal_document"))
            assertEquals(0L,FiscalCutover.count(db.readableDatabase,"fiscal_outbox"))
            assertEquals(20000L,inventory.balance().getValue(a.id))
            val items=listOf(a to BigDecimal.ONE)
            assertEquals(1L,ledger.checkout(id,customer,items,business,setup,r,o))
            assertEquals(1L,ledger.checkout(id,customer,items,business,setup,r,o))
            assertEquals(10000L,inventory.balance().getValue(a.id))
            assertEquals(1L,FiscalCutover.count(db.readableDatabase,"fiscal_document"))
            assertEquals(1L,FiscalCutover.count(db.readableDatabase,"fiscal_outbox"))
            assertTrue(runCatching{ledger.checkout(id,customer,listOf(a to BigDecimal("2")),business,setup,r,o)}.isFailure)
            val archive=SecureRecords.exportWorkspace(ctx,db)
            val broken=org.json.JSONObject(archive)
            val journals=broken.getJSONObject("journals")
            val events=journals.getJSONArray("stock_event")
            events.remove(events.length()-1)
            journals.getJSONArray("stock_balance").getJSONObject(0).put("quantity",20000L)
            assertTrue(runCatching{SecureRecords.restoreWorkspace(ctx,broken.toString(),target)}.isFailure)
            SecureRecords.restoreWorkspace(ctx,archive,target)
            assertEquals(10000L,Inventory(ctx,target).balance().getValue(a.id))
            assertEquals(1L,FiscalCutover.count(target.readableDatabase,"fiscal_document"))
        }finally{room.close();db.close();target.close();ctx.deleteDatabase(name);ctx.deleteDatabase(targetName)}
    }

    @Test fun atomicStockBatchRollbackAndDeterministicIdentity(){
        if(!BuildConfig.DEMO_MODE)return
        val ctx=InstrumentationRegistry.getInstrumentation().targetContext
        val name="pos-"+UUID.randomUUID()+".db"
        val db=RecordDatabase(ctx,name)
        try{
            val a=Product(name="A",code="A",price=BigDecimal.ONE,vat=BigDecimal.ZERO,service=false)
            val b=a.copy(id=UUID.randomUUID().toString(),name="B",code="B")
            val inventory=Inventory(ctx,db)
            inventory.post(UUID.randomUUID().toString(),a,BigDecimal("2"),true,"Test")
            val document=UUID.randomUUID().toString()
            val sql=db.writableDatabase
            fun batch(items:List<Pair<Product,BigDecimal>>){
                SecureRecords.withRecordLock{
                    sql.beginTransaction()
                    try{inventory.settlePos(sql,document,System.currentTimeMillis(),items);sql.setTransactionSuccessful()}
                    finally{sql.endTransaction()}
                }
            }
            assertTrue(runCatching{batch(listOf(a to BigDecimal.ONE,b to BigDecimal.ONE))}.isFailure)
            assertEquals(20000L,inventory.balance().getValue(a.id))
            batch(listOf(a to BigDecimal.ONE))
            assertEquals(10000L,inventory.balance().getValue(a.id))
            assertTrue(runCatching{batch(listOf(a to BigDecimal.ONE))}.isFailure)
            assertEquals(10000L,inventory.balance().getValue(a.id))
            assertEquals(Inventory.posEventId(document,a.id),inventory.history().first().id)
        }finally{db.close();ctx.deleteDatabase(name)}
    }
}

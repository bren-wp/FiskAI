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

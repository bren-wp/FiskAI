package hr.brendigo.fiskai

import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import hr.brendigo.fiskai.room.FiscalDocument
import hr.brendigo.fiskai.room.FiscalRoomDatabase
import org.json.JSONObject
import org.junit.Assert.*
import org.junit.Test
import org.junit.runner.RunWith
import java.math.BigDecimal
import java.util.UUID

@RunWith(AndroidJUnit4::class)
class PaymentPreparationInstrumentedTest {
    @Test fun explicitDemoPaymentPreparationAndBackup() {
        val ctx=InstrumentationRegistry.getInstrumentation().targetContext
        val sourceName="payment-source-"+UUID.randomUUID()+".db"
        val targetName="payment-target-"+UUID.randomUUID()+".db"
        val legacyName="payment-v4-"+UUID.randomUUID()+".db"
        val legacy=RecordDatabase(ctx,legacyName)
        val legacyRoom=FiscalRoomDatabase.open(ctx,legacyName)
        val source=RecordDatabase(ctx,sourceName)
        val target=RecordDatabase(ctx,targetName)
        val room=FiscalRoomDatabase.open(ctx,sourceName)
        val targetRoom=FiscalRoomDatabase.open(ctx,targetName)
        try {
            if(!BuildConfig.DEMO_MODE) {
                assertTrue(runCatching{PaymentPreparationStore.prepare(ctx,source,"invalid","invalid")}.isFailure)
                return
            }
            FiscalCutover.ensure(ctx,source,null)
            val business=BusinessProfile(name="DEMO",oib="12345678903",address="Test",city="Test",vatRegistered=true)
            val register=Register("PP1","1","DEMO blagajna")
            val operator=Operator("OP1","Test","12345678903")
            val secure=SecureRecords(ctx,"fiskai_demo_receipts",source)
            val date="2026-11-27"
            val now=java.text.SimpleDateFormat("yyyy-MM-dd",java.util.Locale.ROOT).apply{
                timeZone=java.util.TimeZone.getTimeZone("Europe/Zagreb")
            }.parse(date)!!.time
            fun issue():String {
                val draft=Draft(kind="Račun",customer="DEMO",oib="",lines=listOf(Line("Test",BigDecimal.ONE,BigDecimal("10.00"),BigDecimal("25"))))
                return room.queue().issueLocal(draft.id,2026,"PP1","1",0,now){number->
                    val id=UUID.randomUUID().toString()
                    val plain=demoSnapshot(draft,business,register,operator,now).put("number",number).put("year",2026).toString()
                    FiscalDocument().apply {
                        this.id=id;draftId=draft.id;year=2026;premise="PP1";registerNo="1"
                        this.number=number;created=now;payload=secure.sealSnapshot(id,plain);digest=FiscalCutover.digest(plain)
                    }
                }.id
            }
            val doc=issue()
            val second=issue()
            val receipts=ReceiptStore(ctx,source,room)
            assertTrue(receipts.cash(business,"TEST-1",date,"12.50","Sintetički dokaz"))
            assertTrue(receipts.cash(business,"TEST-2",date,"1.00","Djelomična naplata"))
            val full=receipts.read().receipts.single{it.reference=="TEST-1"}
            val mismatch=receipts.read().receipts.single{it.reference=="TEST-2"}
            assertEquals(setOf(doc,second),receipts.demoPaymentSelection(full.id).choices.map{it.id}.toSet())
            assertEquals(setOf(doc,second),receipts.demoPaymentSelection(mismatch.id).choices.map{it.id}.toSet())
            val event=receipts.prepareDemoPayment(full.id,doc)
            val linked=receipts.demoPaymentSelection(full.id)
            assertTrue(linked.linked)
            assertEquals(doc,linked.choices.single().id)
            assertEquals(event,receipts.prepareDemoPayment(full.id,doc))
            assertTrue(runCatching{receipts.prepareDemoPayment(full.id,second)}.isFailure)
            assertTrue(runCatching{source.writableDatabase.execSQL("UPDATE demo_payment_preparation SET payload='tampered'")}.isFailure)
            assertTrue(runCatching{source.writableDatabase.execSQL("INSERT OR REPLACE INTO demo_payment_preparation SELECT * FROM demo_payment_preparation")}.isFailure)
            val legacyBackup=JSONObject(SecureRecords.exportWorkspace(ctx,source)).put("version",4)
            val legacyPayment=legacyBackup.getJSONArray("paymentPreparations").getJSONObject(0)
            for(key in listOf("legalDecisionFormat","ruleFrom","ruleUntil","legalSource","deadlineKind","catalogSha256"))legacyPayment.remove(key)
            SecureRecords.restoreWorkspace(ctx,legacyBackup.toString(),legacy)
            assertFalse(JSONObject(SecureRecords.exportWorkspace(ctx,legacy)).getJSONArray("paymentPreparations").getJSONObject(0).has("legalDecisionFormat"))
            assertEquals(event,ReceiptStore(ctx,legacy,legacyRoom).prepareDemoPayment(full.id,doc))
            assertEquals(0L,ReceiptStore(ctx,legacy,legacyRoom).demoPaymentSelection(full.id).choices.single().remainingCents)
            assertTrue(runCatching{receipts.prepareDemoPayment(mismatch.id,doc)}.isFailure)
            assertEquals(second,receipts.demoPaymentSelection(mismatch.id).choices.single().id)
            val partialEvent=receipts.prepareDemoPayment(mismatch.id,second)
            val partial=requireNotNull(RoomDemoLedger(ctx,source,room,null).accounting(business.oib,
                AccountingOverview.Period(date,date)).posting)
            assertEquals(1350L,partial.allocated);assertEquals(1150L,partial.closingReceivable)
            val later=requireNotNull(RoomDemoLedger(ctx,source,room,null).accounting(business.oib,
                AccountingOverview.Period("2026-11-28","2026-11-30")).posting)
            assertEquals(1150L,later.openingReceivable);assertEquals(1150L,later.closingReceivable)
            assertEquals(1150L,receipts.demoPaymentSelection(mismatch.id).choices.single().remainingCents)
            assertEquals(partialEvent,receipts.prepareDemoPayment(mismatch.id,second))
            assertTrue(receipts.cash(business,"TEST-3",date,"11.51","Preplata"))
            val over=receipts.read().receipts.single{it.reference=="TEST-3"}
            assertTrue(runCatching{receipts.prepareDemoPayment(over.id,second)}.isFailure)
            assertTrue(receipts.demoPaymentSelection(over.id).choices.isEmpty())
            assertTrue(receipts.cash(business,"TEST-4",date,"11.50","Završna naplata"))
            val finalPayment=receipts.read().receipts.single{it.reference=="TEST-4"}
            assertEquals(1150L,receipts.demoPaymentSelection(finalPayment.id).choices.single().remainingCents)
            assertEquals(second,receipts.demoPaymentSelection(finalPayment.id).choices.first().id)
            val finalEvent=receipts.prepareDemoPayment(finalPayment.id,second)
            assertEquals(0L,receipts.demoPaymentSelection(finalPayment.id).choices.single().remainingCents)
            val accounting=RoomDemoLedger(ctx,source,room,null).accounting(business.oib,AccountingOverview.Period(date,date))
            val posting=requireNotNull(accounting.posting)
            assertEquals(2500L,accounting.gross)
            assertEquals(500L,accounting.tax)
            assertEquals(2500L,posting.allocated)
            assertEquals(3,posting.payments)
            assertEquals(5000L,posting.debit)
            assertEquals(posting.debit,posting.credit)
            assertEquals(0L,posting.closingReceivable)
            assertEquals(RoomAccountingJournal.Account("RECEIVABLE",2500L,2500L),posting.accounts.first())
            assertEquals(RoomAccountingJournal.Account("CASH",2500L,0L),posting.accounts.single{it.code=="CASH"})
            val next=requireNotNull(RoomDemoLedger(ctx,source,room,null).accounting(business.oib,
                AccountingOverview.Period("2026-11-28","2026-11-30")).posting)
            assertEquals(0L,next.openingReceivable);assertEquals(0L,next.closingReceivable);assertEquals(0L,next.debit)
            val syncEvents=receipts.demoSyncEvents(business)
            assertEquals(3,syncEvents.size)
            val report=ReportingOverview.build(business.oib,"2026-12-21",syncEvents,emptyList())
            assertEquals(3,report.payments)
            assertEquals(2500L,report.totalCents)
            assertEquals(3,report.pastDue)
            assertEquals(listOf(ReportingOverview.Month("2026-12-20",3,2500L)),report.months)
            assertEquals(0,ReportingOverview.build(business.oib,"2026-12-20",syncEvents,emptyList()).pastDue)
            assertTrue(runCatching{ReportingOverview.build(business.oib,"2026-12-21",syncEvents+syncEvents.first(),emptyList())}.isFailure)
            val invalid=JSONObject(syncEvents.first().toString()).put("deadlineDate","2026-12-19")
            assertTrue(runCatching{ReportingOverview.build(business.oib,"2026-12-21",listOf(invalid),emptyList())}.isFailure)
            assertTrue(receipts.demoSyncEvents(business.copy(oib="00000000001")).isEmpty())
            val subject="71000000-0000-4000-8000-000000000001"
            val envelope=JSONObject(DemoDocumentExchange.export(ctx,source,business.oib,subject))
            val payload=android.util.Base64.decode(envelope.getString("payload"),android.util.Base64.NO_WRAP)
            val signature=android.util.Base64.decode(envelope.getString("signature"),android.util.Base64.NO_WRAP)
            val enrollment=DemoDeviceIdentity.enrollment()
            val publicKey=java.security.KeyFactory.getInstance("EC").generatePublic(java.security.spec.X509EncodedKeySpec(
                android.util.Base64.decode(enrollment.publicKey,android.util.Base64.NO_WRAP)))
            assertTrue(java.security.Signature.getInstance("SHA256withECDSA").run{initVerify(publicKey);update(payload);verify(signature)})
            val bundle=JSONObject(payload.toString(Charsets.UTF_8))
            assertEquals(subject,bundle.getString("subjectId"))
            assertEquals(business.oib,bundle.getString("ownerOib"))
            val docs=bundle.getJSONArray("documents")
            assertEquals(2,docs.length())
            val exportedIds=mutableSetOf<String>()
            for(i in 0 until docs.length()){
                val row=docs.getJSONObject(i)
                val id=row.getString("documentId")
                exportedIds.add(id)
                assertEquals(room.queue().document(id).digest,row.getString("digest"))
                assertEquals(FiscalCutover.digest(row.getString("snapshot")),row.getString("digest"))
                assertEquals("DEMO",JSONObject(row.getString("snapshot")).getString("environment"))
            }
            assertEquals(setOf(doc,second),exportedIds)
            val replicaSubject=UUID.randomUUID().toString()
            val replicaUrl="https://example.test/api.php"
            val replicaScope=FiscalCutover.digest("DEMO_DOCUMENT_REPLICA_V1\u0000"+DemoSyncClient.endpoint(replicaUrl).toASCIIString()+"\u0000"+replicaSubject+"\u0000"+business.oib)
            val replicaFile=java.io.File(ctx.noBackupFilesDir,"demo-document-replica/"+replicaScope+".checkpoint")
            try{
                val snapshot=JSONObject().put("protocol",1).put("subjectId",replicaSubject).put("ownerOib",business.oib)
                    .put("status","DEMO_DOCUMENT_SNAPSHOT").put("documents",docs)
                val remote=DemoDocumentJournal.snapshot(snapshot,replicaSubject,business.oib)
                val journal=DemoDocumentJournal(ctx,source)
                val result=journal.reconcileAndSave(replicaUrl,replicaSubject,business.oib,listOf(remote.first()),snapshot)
                assertEquals(1,result.matched)
                assertEquals(listOf(remote.last()),result.remoteOnly)
                assertFalse(replicaFile.readText().contains(doc))
                assertEquals(result,DemoDocumentJournal(ctx,source).reconcileAndSave(replicaUrl,replicaSubject,business.oib,listOf(remote.first()),snapshot))
                val shorter=JSONObject(snapshot.toString()).put("documents",org.json.JSONArray().put(docs.getJSONObject(0)))
                assertTrue(runCatching{journal.reconcileAndSave(replicaUrl,replicaSubject,business.oib,emptyList(),shorter)}.isFailure)
                val changed=remote.first().copy(digest="0".repeat(64))
                assertTrue(runCatching{DemoDocumentJournal.compare(listOf(changed),remote,emptyList())}.isFailure)
                assertTrue(runCatching{DemoDocumentJournal.snapshot(snapshot,replicaSubject,"00000000001")}.isFailure)
                assertEquals(setOf(doc,second),room.queue().history().map{it.id}.toSet())
            }finally{android.util.AtomicFile(replicaFile).delete()}
            assertTrue(runCatching{DemoDocumentExchange.export(ctx,source,"00000000001",subject)}.isFailure)
            val request=DemoSyncClient.request(subject,syncEvents)
            assertEquals(subject,request.getString("subjectId"))
            assertFalse(request.toString().contains(business.oib))
            assertFalse(request.toString().contains("Sintetički dokaz"))
            val ack=JSONObject().put("protocol",1).put("subjectId",subject).put("status","DEMO_METADATA_STORED")
                .put("accepted",org.json.JSONArray(syncEvents.map{it.getString("eventId")}))
            DemoSyncClient.verifyAck(subject,syncEvents,ack)
            val badAck=JSONObject(ack.toString()).put("subjectId","71000000-0000-4000-8000-000000000002")
            assertTrue(runCatching{DemoSyncClient.verifyAck(subject,syncEvents,badAck)}.isFailure)
            val exported=SecureRecords.exportWorkspace(ctx,source)
            val root=JSONObject(exported)
            assertEquals(5,root.getInt("version"))
            val array=root.getJSONArray("paymentPreparations")
            assertEquals(3,array.length())
            assertEquals(3,source.readableDatabase.rawQuery("SELECT COUNT(*) FROM legal_decision_ledger",null).use{it.moveToFirst();it.getInt(0)})
            assertTrue(runCatching{source.writableDatabase.execSQL("UPDATE legal_decision_ledger SET payload=\'tampered\'")}.isFailure)
            assertTrue(runCatching{source.writableDatabase.execSQL("DELETE FROM legal_decision_ledger")}.isFailure)
            assertTrue(runCatching{source.writableDatabase.execSQL("INSERT OR REPLACE INTO legal_decision_ledger SELECT * FROM legal_decision_ledger")}.isFailure)
            val prepared=(0 until array.length()).map{array.getJSONObject(it)}.single{it.getString("eventId")==event}
            assertEquals("2026-12-20",prepared.getString("deadlineDate"))
            assertEquals(3,prepared.getInt("legalDecisionFormat"))
            assertEquals(LegalRuleCatalog.CATALOG_SHA256,prepared.getString("catalogSha256"))
            val revision=LegalDecisionStore.auditRevision(ctx,source,full.id,RegulatoryVector.resolver())
            // The first signed synthetic catalog has the same 2026 interval, but different bytes.
            val fixture=RegulatoryVector.data
            val oldBytes=android.util.Base64.decode(fixture.getJSONArray("catalogs").getString(0),android.util.Base64.NO_WRAP)
            val oldDigest=HistoricalLegalDecisionResolver.digest(oldBytes)
            assertNotEquals(LegalRuleCatalog.CATALOG_SHA256,oldDigest)
            val historicalBackup=JSONObject(exported)
            val historicalRows=historicalBackup.getJSONArray("paymentPreparations")
            val historical=(0 until historicalRows.length()).map{historicalRows.getJSONObject(it)}.single{it.getString("receiptId")==full.id}
            historical.put("catalogSha256",oldDigest)
            val historicalName="payment-history-"+UUID.randomUUID()+".db"
            val historicalDb=RecordDatabase(ctx,historicalName)
            try {
                assertTrue(runCatching{SecureRecords.restoreWorkspace(ctx,historicalBackup.toString(),historicalDb)}.isFailure)
                assertTrue(historicalDb.readableDatabase.rawQuery("SELECT 1 FROM fiscal_document",null).use{!it.moveToFirst()})
                val resolver=RegulatoryVector.resolver()
                SecureRecords.restoreWorkspace(ctx,historicalBackup.toString(),historicalDb,resolver)
                val restored=JSONObject(SecureRecords.exportWorkspace(ctx,historicalDb,resolver)).getJSONArray("paymentPreparations")
                val restoredRow=(0 until restored.length()).map{restored.getJSONObject(it)}.single{it.getString("receiptId")==full.id}
                assertEquals(oldDigest,restoredRow.getString("catalogSha256"))
                assertEquals(event,restoredRow.getString("eventId"))
                assertEquals(1,LegalDecisionStore.auditRevision(ctx,historicalDb,full.id,resolver).sequence)
            }finally{historicalDb.close();ctx.deleteDatabase(historicalName)}
            assertEquals(2,revision.sequence)
            assertEquals("HR-F2-2026-v1",revision.rule?.version)
            assertEquals("2026-01-01",prepared.getString("ruleFrom"))
            assertEquals("2027-01-01",prepared.getString("ruleUntil"))
            assertEquals("MONTHLY_STATUTORY_DATE",prepared.getString("deadlineKind"))
            val badDigest=JSONObject(exported)
            badDigest.getJSONArray("paymentPreparations").getJSONObject(0).put("catalogSha256","0".repeat(64))
            assertTrue(runCatching{SecureRecords.restoreWorkspace(ctx,badDigest.toString(),target)}.isFailure)
            val badRule=JSONObject(exported)
            badRule.getJSONArray("paymentPreparations").getJSONObject(0).put("ruleUntil","2027-02-01")
            assertTrue(runCatching{SecureRecords.restoreWorkspace(ctx,badRule.toString(),target)}.isFailure)
            assertTrue(target.readableDatabase.rawQuery("SELECT 1 FROM fiscal_document",null).use{!it.moveToFirst()})
            assertEquals(event,prepared.getString("eventId"))
            val bad=JSONObject(exported)
            bad.getJSONArray("paymentPreparations").getJSONObject(0).put("amountCents",999)
            assertTrue(runCatching{SecureRecords.restoreWorkspace(ctx,bad.toString(),target)}.isFailure)
            assertTrue(target.readableDatabase.rawQuery("SELECT 1 FROM fiscal_document",null).use{!it.moveToFirst()})
            val badVersion=JSONObject(exported).put("version",4)
            assertTrue(runCatching{SecureRecords.restoreWorkspace(ctx,badVersion.toString(),target)}.isFailure)
            SecureRecords.restoreWorkspace(ctx,exported,target)
            assertEquals(3,target.readableDatabase.rawQuery("SELECT COUNT(*) FROM legal_decision_ledger",null).use{it.moveToFirst();it.getInt(0)})
            assertEquals(event,ReceiptStore(ctx,target,targetRoom).prepareDemoPayment(full.id,doc))
            assertEquals(finalEvent,ReceiptStore(ctx,target,targetRoom).prepareDemoPayment(finalPayment.id,second))
            assertEquals(0L,ReceiptStore(ctx,target,targetRoom).demoPaymentSelection(finalPayment.id).choices.single().remainingCents)
            assertEquals(3,JSONObject(SecureRecords.exportWorkspace(ctx,target)).getJSONArray("paymentPreparations").length())
            assertTrue(runCatching{SecureRecords.restoreWorkspace(ctx,exported,target)}.isFailure)
        }finally{
            room.close();targetRoom.close();legacyRoom.close();source.close();target.close();legacy.close()
            ctx.deleteDatabase(sourceName);ctx.deleteDatabase(targetName);ctx.deleteDatabase(legacyName)
        }
    }
    @Test fun demoSyncEndpointRestrictions() {
        assertEquals("https://example.test/fiskai/api.php?action=demo-sync",DemoSyncClient.endpoint("https://example.test/fiskai/api.php").toString())
        for(url in listOf("http://example.test/api.php","https://user@example.test/api.php",
            "https://example.test/api.php?extra=1","https://example.test/api.php#fragment",
            "https://example.test:8080/api.php","https://example.test/other.php",
            "https://example.test/../api.php","https://example.test/%61pi.php")) {
            assertTrue(url,runCatching{DemoSyncClient.endpoint(url)}.isFailure)
        }
    }
    @Test fun durableSyncCheckpointRejectsRollbackAndConflict() {
        if(!BuildConfig.DEMO_MODE)return
        val ctx=InstrumentationRegistry.getInstrumentation().targetContext
        val subject=UUID.randomUUID().toString()
        val owner="12345678903"
        val url="https://example.test/api.php"
        val id=FiscalCutover.digest("DEMO_SYNC_V1\u0000"+DemoSyncClient.endpoint(url).toASCIIString()+"\u0000"+subject+"\u0000"+owner)
        val file=java.io.File(ctx.noBackupFilesDir,"demo-sync/"+id+".checkpoint")
        fun row()=JSONObject().put("eventId",UUID.randomUUID().toString())
            .put("receiptId",FiscalCutover.digest(UUID.randomUUID().toString()))
            .put("documentId",UUID.randomUUID().toString()).put("evidenceSha256",FiscalCutover.digest("test"))
            .put("eventDate","2026-12-31").put("amountCents",1250)
            .put("ruleVersion","HR-F2-2026-v1").put("deadlineDate","2027-01-20")
        val first=row()
        val remoteOnly=row()
        try {
            val remote=listOf(first,remoteOnly)
            val snapshot=JSONObject().put("protocol",1).put("subjectId",subject)
                .put("status","DEMO_METADATA_SNAPSHOT").put("events",org.json.JSONArray(remote))
            val validated=DemoSyncClient.snapshot(subject,snapshot)
            val local=JSONObject(first.toString()).put("environment","DEMO").put("kind","DEMO_PAYMENT_PREPARATION")
            assertEquals(DemoSyncJournal.Result(1,1,2),DemoSyncJournal(ctx).reconcileAndSave(url,subject,owner,listOf(local),validated))
            assertTrue(file.exists())
            assertFalse(file.readText().contains(first.getString("eventId")))
            assertEquals(DemoSyncJournal.Result(1,1,2),DemoSyncJournal(ctx).reconcileAndSave(url,subject,owner,listOf(local),validated))
            assertTrue(runCatching{DemoSyncJournal(ctx).reconcileAndSave(url,subject,owner,listOf(local),listOf(first))}.isFailure)
            val conflict=JSONObject(first.toString()).put("amountCents",1251)
            assertTrue(runCatching{DemoSyncJournal(ctx).reconcileAndSave(url,subject,owner,listOf(local),listOf(conflict,remoteOnly))}.isFailure)
            assertTrue(runCatching{DemoSyncClient.snapshot(UUID.randomUUID().toString(),snapshot)}.isFailure)
            val duplicate=JSONObject(snapshot.toString()).put("events",org.json.JSONArray(listOf(first,first)))
            assertTrue(runCatching{DemoSyncClient.snapshot(subject,duplicate)}.isFailure)
            assertEquals(DemoSyncJournal.Result(1,1,2),DemoSyncJournal(ctx).reconcileAndSave(url,subject,owner,listOf(local),validated))
            file.writeText("corrupted")
            assertTrue(runCatching{DemoSyncJournal(ctx).reconcileAndSave(url,subject,owner,listOf(local),validated)}.isFailure)
        }finally{android.util.AtomicFile(file).delete()}
    }
    @Test fun installationKeySignsExactChallengeAndCannotExportPrivateKey() {
        if(!BuildConfig.DEMO_MODE)return
        val enrolled=DemoDeviceIdentity.enrollment()
        assertEquals(enrolled,DemoDeviceIdentity.enrollment())
        val bytes=android.util.Base64.decode(enrolled.publicKey,android.util.Base64.NO_WRAP)
        assertEquals(DemoDeviceIdentity.digest(bytes),enrolled.fingerprint)
        val publicKey=java.security.KeyFactory.getInstance("EC").generatePublic(java.security.spec.X509EncodedKeySpec(bytes))
        val subject="81000000-0000-4000-8000-000000000001"
        val device="81000000-0000-4000-8000-000000000002"
        val nonce="a".repeat(64);val token="b".repeat(64)
        val body="{\"protocol\":1,\"subjectId\":\"$subject\"}".toByteArray(Charsets.UTF_8)
        val msg=DemoDeviceIdentity.message("demo-sync-pull",subject,device,nonce,token,body)
        val expected=listOf("FISKAI-DEMO-PROOF-V1","demo-sync-pull",subject,device,nonce,
            DemoDeviceIdentity.digest(token.toByteArray()),DemoDeviceIdentity.digest(body)).joinToString("\n")
        assertArrayEquals(expected.toByteArray(Charsets.UTF_8),msg)
        val sig=android.util.Base64.decode(DemoDeviceIdentity.sign(msg),android.util.Base64.NO_WRAP)
        fun verify(value:ByteArray):Boolean {
            val verifier=java.security.Signature.getInstance("SHA256withECDSA")
            verifier.initVerify(publicKey)
            verifier.update(value)
            return verifier.verify(sig)
        }
        assertTrue(verify(msg))
        assertFalse(verify(DemoDeviceIdentity.message("demo-sync",subject,device,nonce,token,body)))
        assertFalse(verify(DemoDeviceIdentity.message("demo-sync-pull",subject,device,"c".repeat(64),token,body)))
        assertFalse(verify(DemoDeviceIdentity.message("demo-sync-pull",subject,device,nonce,token,body+byteArrayOf(32))))
        val store=java.security.KeyStore.getInstance("AndroidKeyStore").apply{load(null)}
        assertNull(store.getKey("fiskai.demo.sync.ec.v1",null).encoded)
    }
}

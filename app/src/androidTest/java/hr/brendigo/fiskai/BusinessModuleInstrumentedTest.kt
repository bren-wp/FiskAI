package hr.brendigo.fiskai

import androidx.test.ext.junit.runners.AndroidJUnit4
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.*
import org.junit.Test
import org.junit.runner.RunWith
import java.math.BigDecimal

@RunWith(AndroidJUnit4::class)
class BusinessModuleInstrumentedTest {
    @Test fun explicitInferenceRequestAndResponse(){
        assertEquals("https://example.test/v1/chat/completions",GenerativeAssistant.endpoint("https://example.test/v1/chat/completions").toString())
        for(url in listOf("http://example.test/v1/chat/completions","https://user@example.test/v1/chat/completions","https://example.test/v1/chat/completions?x=1","https://example.test:8080/v1/chat/completions")){
            assertTrue(runCatching{GenerativeAssistant.endpoint(url)}.isFailure)
        }
        val payload=GenerativeAssistant.request("local-model:latest","Kako pripremiti ponudu?")
        assertFalse(payload.getBoolean("stream"));assertEquals(2,payload.getJSONArray("messages").length())
        val reply=JSONObject().put("choices",JSONArray().put(JSONObject().put("message",JSONObject().put("role","assistant").put("content","Primjer odgovora."))))
        assertEquals("Primjer odgovora.",GenerativeAssistant.answer(reply))
        assertTrue(runCatching{GenerativeAssistant.answer(JSONObject())}.isFailure)
    }
    @Test fun priceDraftRequiresEvidenceAndNeverIncludesArchivedRows(){
        val retail=RetailPrice(BigDecimal("12.50"),BigDecimal("10.00"),"2026-11-30","Evidencija",false,1)
        val product=Product(name="Usluga",code="S1",price=BigDecimal("10"),vat=BigDecimal("25"),service=true,retail=retail)
        val draft=JSONObject(PriceListPreparation.prepare("12345678903","ZA_SVA_PRODAJNA_MJESTA","",true,listOf(product,product.copy(id="other",archived=true))))
        assertEquals("USLUGE",draft.getString("kind"));assertEquals(1,draft.getJSONArray("rows").length())
        assertEquals("12.50",draft.getJSONArray("rows").getJSONObject(0).getString("maloprodajna_cijena"))
        assertTrue(runCatching{PriceListPreparation.prepare("12345678903","ZA_SVA_PRODAJNA_MJESTA","",true,listOf(product.copy(retail=null)))}.isFailure)
        assertTrue(runCatching{PriceListPreparation.prepare("12345678903","ZA_SVA_PRODAJNA_MJESTA","",true,listOf(product.copy(name="=unsafe")))}.isFailure)
    }
}

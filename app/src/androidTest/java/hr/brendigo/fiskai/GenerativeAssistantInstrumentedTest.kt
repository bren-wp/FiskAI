package hr.brendigo.fiskai

import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.*
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class GenerativeAssistantInstrumentedTest {
    @Test fun onlyExplicitConversationContextIsSent() {
        val prior=GenerativeAssistant.Turn("Prvo pitanje","Prvi odgovor")
        val isolated=GenerativeAssistant.request("model","Novo pitanje").getJSONArray("messages")
        assertEquals(2,isolated.length())
        val continued=GenerativeAssistant.request("model","Novo pitanje",listOf(prior)).getJSONArray("messages")
        assertEquals(4,continued.length())
        assertEquals("user",continued.getJSONObject(1).getString("role"))
        assertEquals("Prvo pitanje",continued.getJSONObject(1).getString("content"))
        assertEquals("assistant",continued.getJSONObject(2).getString("role"))
        assertEquals("Novo pitanje",continued.getJSONObject(3).getString("content"))
        assertTrue(runCatching{GenerativeAssistant.request("model","Novo pitanje",List(5){prior})}.isFailure)
        assertTrue(runCatching{GenerativeAssistant.request("model","Novo pitanje",listOf(prior.copy(answer="")))}.isFailure)
    }
}

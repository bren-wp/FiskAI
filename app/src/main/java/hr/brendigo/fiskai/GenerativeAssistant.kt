package hr.brendigo.fiskai

import org.json.JSONArray
import org.json.JSONObject
import java.net.URI
import java.net.Proxy
import java.io.ByteArrayOutputStream
import javax.net.ssl.HttpsURLConnection

/** User-operated HTTPS inference endpoint. No workspace data, tools, or persistent secrets. */
internal object GenerativeAssistant {
    private const val MAX_RESPONSE=128*1024
    fun endpoint(value:String):URI {
        val uri=URI(value.trim())
        require(uri.scheme=="https"&&uri.host!=null&&uri.rawUserInfo==null&&uri.rawQuery==null&&uri.rawFragment==null)
        require(uri.port in setOf(-1,443)&&uri.rawPath=="/v1/chat/completions")
        return uri
    }
    data class Turn(val question:String,val answer:String)
    const val MAX_TURNS=4
    fun request(model:String,question:String,history:List<Turn> = emptyList()):JSONObject {
        require(model.matches(Regex("[A-Za-z0-9._:/-]{1,128}")))
        require(question.isNotBlank()&&question.length<=4000)
        require(history.size<=MAX_TURNS)
        val messages=JSONArray().put(JSONObject().put("role","system").put("content","Odgovaraj na hrvatskom. Pruži informativnu pomoć za poslovanje. Ne tvrdi da je izvršena fiskalizacija, knjiženje ili zakonska provjera. Ne izmišljaj pravne izvore. Ne traži vjerodajnice ili osobne podatke."))
        for(turn in history){
            require(turn.question.isNotBlank()&&turn.question.length<=4000&&turn.answer.isNotBlank()&&turn.answer.length<=24000)
            messages.put(JSONObject().put("role","user").put("content",turn.question))
            messages.put(JSONObject().put("role","assistant").put("content",turn.answer))
        }
        messages.put(JSONObject().put("role","user").put("content",question))
        return JSONObject().put("model",model).put("stream",false).put("max_tokens",600).put("messages",messages)
            .also{require(it.toString().toByteArray(Charsets.UTF_8).size<=512*1024)}
    }
    fun answer(response:JSONObject):String {
        val choices=response.getJSONArray("choices")
        require(choices.length()==1)
        val message=choices.getJSONObject(0).getJSONObject("message")
        require(message.getString("role")=="assistant"&&!message.has("tool_calls"))
        return message.getString("content").trim().also{require(it.isNotBlank()&&it.length<=24000)}
    }
    fun generate(url:String,model:String,token:String,question:String,history:List<Turn> = emptyList()):String {
        require(token.isEmpty()||token.matches(Regex("[!-~]{1,512}")))
        val body=request(model,question,history).toString().toByteArray(Charsets.UTF_8)
        val conn=endpoint(url).toURL().openConnection(Proxy.NO_PROXY) as HttpsURLConnection
        try{
            conn.instanceFollowRedirects=false
            conn.connectTimeout=10000;conn.readTimeout=60000
            conn.requestMethod="POST";conn.doOutput=true;conn.useCaches=false
            conn.setRequestProperty("Content-Type","application/json; charset=utf-8")
            conn.setRequestProperty("Accept","application/json")
            conn.setRequestProperty("Accept-Encoding","identity")
            if(token.isNotEmpty())conn.setRequestProperty("Authorization","Bearer "+token)
            conn.setFixedLengthStreamingMode(body.size)
            conn.outputStream.use{it.write(body)}
            require(conn.responseCode==200){"Inference unavailable"}
            require(conn.contentType?.substringBefore(';')?.trim()?.equals("application/json",true)==true)
            val bytes=conn.inputStream.use{input->
                val out=ByteArrayOutputStream();val buffer=ByteArray(8192)
                while(true){val n=input.read(buffer);if(n<0)break;require(n>0&&n<=MAX_RESPONSE-out.size());out.write(buffer,0,n)}
                out.toByteArray()
            }
            return answer(JSONObject(bytes.toString(Charsets.UTF_8)))
        }finally{conn.disconnect()}
    }
}

package hr.brendigo.fiskai

import androidx.compose.foundation.layout.*
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.PasswordVisualTransformation
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

@Composable
internal fun GenerativeAssistantScreen(){
    val scope=rememberCoroutineScope()
    var endpoint by remember{mutableStateOf("")}
    var model by remember{mutableStateOf("")}
    var token by remember{mutableStateOf("")}
    var question by remember{mutableStateOf("")}
    var consent by remember{mutableStateOf(false)}
    var history by remember{mutableStateOf(emptyList<GenerativeAssistant.Turn>())}
    var includeHistory by remember{mutableStateOf(false)}
    var message by remember{mutableStateOf("")}
    var busy by remember{mutableStateOf(false)}
    Text("AI asistent",style=MaterialTheme.typography.headlineSmall,fontWeight=FontWeight.Bold)
    Text("Povežite vlastiti pouzdani AI servis. FiskAI ne šalje račune, kontakte ni druge poslovne evidencije. Šalje se samo pitanje koje unesete i, ako to posebno odaberete, najviše četiri prethodne razmjene iz ovog razgovora. Povijest je privremena i ne sprema se na uređaj.")
    Panel{
        OutlinedTextField(endpoint,{endpoint=it.take(300);consent=false;history=emptyList();includeHistory=false},enabled=!busy,label={Text("HTTPS adresa AI servisa")},placeholder={Text("https://…/v1/chat/completions")},singleLine=true,modifier=Modifier.fillMaxWidth())
        OutlinedTextField(model,{model=it.take(128);consent=false;history=emptyList();includeHistory=false},enabled=!busy,label={Text("Naziv modela")},singleLine=true,modifier=Modifier.fillMaxWidth())
        OutlinedTextField(token,{token=it.take(512)},enabled=!busy,label={Text("Pristupni token (ako je potreban)")},visualTransformation=PasswordVisualTransformation(),singleLine=true,modifier=Modifier.fillMaxWidth())
        OutlinedTextField(question,{question=it.take(4000);consent=false},enabled=!busy,label={Text("Vaše pitanje")},modifier=Modifier.fillMaxWidth())
        if(history.isNotEmpty())Row{
            Checkbox(checked=includeHistory,onCheckedChange={includeHistory=it;consent=false},enabled=!busy)
            Text("Pošalji i prethodne razmjene ("+history.takeLast(GenerativeAssistant.MAX_TURNS).size+").")
        }
        Row{
            Checkbox(checked=consent,onCheckedChange={consent=it},enabled=!busy)
            Text("Pristajem poslati pitanje i odabrani kontekst razgovora na unesenu adresu. Ne unosim osobne, povjerljive ili porezne podatke.")
        }
        Button(enabled=consent&&!busy&&question.isNotBlank()&&model.isNotBlank()&&endpoint.isNotBlank(),onClick={
            val url=endpoint;val m=model;val key=token;val q=question
            val prior=if(includeHistory)history.takeLast(GenerativeAssistant.MAX_TURNS) else emptyList()
            token="";consent=false;busy=true;message=""
            scope.launch{
                try{
                    val result=withContext(Dispatchers.IO){runCatching{GenerativeAssistant.generate(url,m,key,q,prior)}}
                    result.onSuccess{history=(prior+GenerativeAssistant.Turn(q,it)).takeLast(GenerativeAssistant.MAX_TURNS);question="";includeHistory=false}.onFailure{message="Odgovor nije dostupan. Provjerite adresu, model i pristup servisu."}
                }finally{busy=false}
            }
        },modifier=Modifier.fillMaxWidth()){Text("Pošalji pitanje")}
        if(busy)LinearProgressIndicator(Modifier.fillMaxWidth())
        if(message.isNotEmpty())Text(message,color=MaterialTheme.colorScheme.error)
    }
    if(history.isNotEmpty())Panel{
        Text("Razgovor",fontWeight=FontWeight.Bold)
        history.forEach{turn->
            Text("Vi",fontWeight=FontWeight.Bold);Text(turn.question)
            Text("FiskAI",fontWeight=FontWeight.Bold);Text(turn.answer)
        }
        Text("Generirani odgovor može sadržavati pogreške. Ne predstavlja pravnu, poreznu ili računovodstvenu potvrdu.")
        OutlinedButton(enabled=!busy,onClick={history=emptyList();question="";includeHistory=false;consent=false},modifier=Modifier.fillMaxWidth()){Text("Očisti razgovor")}
    }
}

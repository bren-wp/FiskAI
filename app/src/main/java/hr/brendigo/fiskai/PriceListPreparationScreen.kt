package hr.brendigo.fiskai

import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.layout.*
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.font.FontWeight
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

@Composable
internal fun PriceListPreparationScreen(business:BusinessProfile,products:List<Product>,onBusy:(Boolean)->Unit){
    val context=LocalContext.current;val scope=rememberCoroutineScope()
    var services by remember{mutableStateOf(false)}
    var site by remember{mutableStateOf("ZA_SVA_PRODAJNA_MJESTA")}
    var location by remember{mutableStateOf("")}
    var pending by remember{mutableStateOf<String?>(null)}
    var busy by remember{mutableStateOf(false)}
    var message by remember{mutableStateOf("")}
    fun working(value:Boolean){busy=value;onBusy(value)}
    val export=rememberLauncherForActivityResult(ActivityResultContracts.CreateDocument("application/json")){uri->
        val payload=pending;pending=null
        if(uri==null||payload==null)working(false) else scope.launch{
            try{
                val result=withContext(Dispatchers.IO){runCatching{
                    val out=context.contentResolver.openOutputStream(uri,"wt")?:error("Missing destination")
                    out.use{it.write(payload.toByteArray(Charsets.UTF_8));it.flush()}
                }}
                message=if(result.isSuccess)"Priprema cjenika je spremljena." else "Izvoz nije uspio. Nepotpunu datoteku nemojte koristiti."
            }finally{working(false)}
        }
    }
    val selected=products.filter{!it.archived&&it.service==services}
    Text("Javni cjenici",style=MaterialTheme.typography.headlineSmall,fontWeight=FontWeight.Bold)
    Panel{
        Row{
            FilterChip(selected=!services,onClick={services=false;message=""},enabled=!busy,label={Text("Roba")})
            FilterChip(selected=services,onClick={services=true;message=""},enabled=!busy,label={Text("Usluge")})
        }
        OutlinedTextField(site,{site=it.take(64)},enabled=!busy,label={Text("Oznaka prodajnog mjesta")},singleLine=true,modifier=Modifier.fillMaxWidth())
        if(site!="ZA_SVA_PRODAJNA_MJESTA")OutlinedTextField(location,{location=it.take(100)},enabled=!busy,label={Text("Vrsta, adresa i oznaka mjesta")},modifier=Modifier.fillMaxWidth())
        Text("Aktivne stavke: "+selected.size)
        Text("Bez evidentirane bazne cijene: "+selected.count{it.retail?.base==null})
        Text("Izvoz pripreme za serverski cjenik. Prije objave provjerite obvezne podatke i primjenjivost pravila; za robu dopunite podatke koji nisu u katalogu. Izvoz nije javna objava.")
        Button(enabled=!busy&&validOib(business.oib)&&selected.isNotEmpty(),onClick={
            val result=runCatching{PriceListPreparation.prepare(business.oib,site,location,services,products)}
            result.onSuccess{pending=it;working(true);export.launch(if(services)"FiskAI-cjenik-usluge.json" else "FiskAI-cjenik-roba.json")}
                .onFailure{message="Provjerite oznaku mjesta, cijene i dokaze za sve aktivne stavke."}
        },modifier=Modifier.fillMaxWidth()){Text("Izvezi pripremu cjenika")}
    }
    if(busy)LinearProgressIndicator(Modifier.fillMaxWidth())
    if(message.isNotEmpty())Text(message)
}

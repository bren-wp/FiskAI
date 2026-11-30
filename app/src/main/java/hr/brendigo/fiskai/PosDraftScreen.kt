package hr.brendigo.fiskai

import androidx.compose.foundation.layout.*
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import kotlinx.coroutines.launch
import java.util.UUID
import androidx.compose.ui.text.font.FontWeight
import java.math.BigDecimal

@Composable
internal fun PosDraftScreen(products:List<Product>,contacts:List<Contact>,business:BusinessProfile,fiscalStore:FiscalSetupStore,save:(Draft)->Boolean){
    val context=LocalContext.current
    var refresh by remember{mutableStateOf(0)}
    val stock by produceState<Result<Map<String,Long>>?>(null,context,refresh){
        value=withContext(Dispatchers.IO){runCatching{Inventory(context).balance()}}
    }
    var cart by remember{mutableStateOf(emptyMap<String,BigDecimal>())}
    var query by remember{mutableStateOf("")}
    var customer by remember{mutableStateOf<Contact?>(null)}
    var message by remember{mutableStateOf("")}
    val scope=rememberCoroutineScope()
    var busy by remember{mutableStateOf(false)}
    var checkoutId by remember{mutableStateOf(UUID.randomUUID().toString())}
    var confirm by remember{mutableStateOf(false)}
    val setup by produceState<FiscalSetup?>(null,context){
        if(BuildConfig.DEMO_MODE)value=withContext(Dispatchers.IO){runCatching{fiscalStore.read()}.getOrNull()}
    }
    var register by remember{mutableStateOf<Register?>(null)}
    var operator by remember{mutableStateOf<Operator?>(null)}
    val lines=products.mapNotNull{p->cart[p.id]?.let{q->Line(p.name,q,p.price,p.vat,p.kpd,p.unitCode)}}
    Text("POS blagajna",style=MaterialTheme.typography.headlineSmall,fontWeight=FontWeight.Bold)
    Panel{
        Text("Košarica za nacrt računa",fontWeight=FontWeight.Bold)
        if(stock==null)Text("Provjera stanja zaliha…")
        else if(stock?.isFailure==true)Text("Stanje zaliha nije potvrđeno.")
        if(!busy)DirectoryPicker(customer?.name ?: "Odaberi kupca",contacts.map{it.name}){customer=contacts[it];checkoutId=UUID.randomUUID().toString()}
        OutlinedTextField(query,{query=it},label={Text("Naziv, šifra ili KPD")},singleLine=true,modifier=Modifier.fillMaxWidth())
        products.filter{it.name.contains(query,true)||it.code.contains(query,true)||it.kpd.contains(query)}.take(50).forEach{p->
            OutlinedButton(enabled=!busy,onClick={
                val current=cart[p.id]?:BigDecimal.ZERO
                if(current<BigDecimal("9999")){cart=cart+(p.id to current.add(BigDecimal.ONE));checkoutId=UUID.randomUUID().toString()}
            },modifier=Modifier.fillMaxWidth()){Text(p.name+" · "+euro(Line(p.name,BigDecimal.ONE,p.price,p.vat).total))}
        }
    }
    Panel{
        Text("Stavke",fontWeight=FontWeight.Bold)
        if(lines.isEmpty())Text("Košarica je prazna.")
        products.filter{cart.containsKey(it.id)}.forEach{p->
            Row{
                Column(Modifier.weight(1f)){
                    Text(p.name);Text(cart[p.id]!!.toPlainString()+" × "+euro(p.price)+" bez PDV-a")
                    if(!p.service)stock?.getOrNull()?.let{balances->
                        val available=StockQuantity.decode(balances[p.id]?:0L)
                        Text("Evidentirano stanje: "+available.toPlainString())
                        if(cart[p.id]!!>available)Text("Količina prelazi evidentirano stanje.",color=MaterialTheme.colorScheme.error)
                    }
                }
                TextButton(enabled=!busy,onClick={
                    val q=cart[p.id]!!.subtract(BigDecimal.ONE)
                    cart=if(q.signum()<=0)cart-p.id else cart+(p.id to q);checkoutId=UUID.randomUUID().toString()
                }){Text("−")}
            }
        }
        Text("Ukupno: "+euro(lines.fold(BigDecimal.ZERO){a,l->a+l.total}),fontWeight=FontWeight.Bold)
        Button(enabled=!busy&&lines.isNotEmpty()&&customer!=null,onClick={
            val c=customer
            if(c!=null&&save(Draft(kind="Račun",customer=c.name,oib=c.oib,lines=lines)))cart=emptyMap()
            else message="Spremanje nije uspjelo."
        },modifier=Modifier.fillMaxWidth()){Text("Spremi nacrt računa")}
        if(BuildConfig.DEMO_MODE){
            setup?.let{config->
                if(!busy){
                    DirectoryPicker(register?.let{it.premise+"/"+it.number}?:"Odaberi uređaj",config.registers.map{it.premise+"/"+it.number}){register=config.registers[it];checkoutId=UUID.randomUUID().toString()}
                    DirectoryPicker(operator?.name?:"Odaberi operatera",config.operators.map{it.name}){operator=config.operators[it];checkoutId=UUID.randomUUID().toString()}
                }
                val enough=stock?.getOrNull()?.let{b->products.filter{!it.service&&cart.containsKey(it.id)}.all{p->
                    runCatching{StockQuantity.encode(cart.getValue(p.id))<=(b[p.id]?:0L)}.getOrDefault(false)
                }}==true
                OutlinedButton(enabled=!busy&&lines.isNotEmpty()&&customer!=null&&register!=null&&operator!=null&&enough&&validOib(business.oib),
                    onClick={confirm=true},modifier=Modifier.fillMaxWidth()){Text("Zaključi DEMO prodaju i razduži zalihe")}
            }
            Text("Testna prodaja stvara lokalnu snimku i skladišni izlaz. Ne provodi naplatu ni fiskalizaciju.")
        }
        if(busy)LinearProgressIndicator(Modifier.fillMaxWidth())
        if(message.isNotEmpty())Text(message)
        Text("Nacrt ne naplaćuje kupca, ne fiskalizira račun i ne razdužuje skladište.")
    }
    if(confirm)AlertDialog(onDismissRequest={confirm=false},title={Text("Potvrditi DEMO prodaju?")},
        text={Text("Testna snimka i skladišni izlaz spremaju se zajedno. Koristite samo testne podatke.")},
        confirmButton={TextButton(onClick={
            confirm=false
            val c=customer;val r=register;val o=operator;val s=setup
            val id=checkoutId
            val selected=products.mapNotNull{p->cart[p.id]?.let{p to it}}
            if(c!=null&&r!=null&&o!=null&&s!=null){
                busy=true
                scope.launch{try{
                    withContext(Dispatchers.IO){runCatching{RoomDemoLedger(context.applicationContext).checkout(id,c,selected,business,s,r,o)}}
                        .onSuccess{cart=emptyMap();checkoutId=UUID.randomUUID().toString();refresh++;message="DEMO snimka "+it+" i skladišni izlaz spremljeni."}
                        .onFailure{refresh++;message="Zaključenje nije potvrđeno. Provjerite stanje i pokušajte ponovno bez izmjene košarice."}
                }finally{busy=false}}
            }
        }){Text("Potvrdi")}},dismissButton={TextButton(onClick={confirm=false}){Text("Odustani")}})
}

package hr.brendigo.fiskai

import androidx.compose.foundation.layout.*
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.font.FontWeight
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale
import java.util.TimeZone

@Composable
internal fun FiscalReportingScreen(business:BusinessProfile,onNavigate:(String)->Unit) {
    val context=LocalContext.current
    var reload by remember{mutableStateOf(0)}
    val today=remember(reload){SimpleDateFormat("yyyy-MM-dd",Locale.ROOT).apply{timeZone=TimeZone.getTimeZone("Europe/Zagreb")}.format(Date())}
    val result by produceState<Result<ReportingOverview.Report>?>(null,business,reload) {
        value=null
        if(validOib(business.oib))value=withContext(Dispatchers.IO){
            runCatching{SecureRecords.withRecordLock {
                val receipts=ReceiptStore(context)
                val events=if(BuildConfig.DEMO_MODE)receipts.demoSyncEvents(business) else emptyList()
                ReportingOverview.build(business.oib,today,events,IncomingInvoiceStore(context).read())
            }}
        }
    }
    Text("eIzvještavanje",style=MaterialTheme.typography.headlineSmall,fontWeight=FontWeight.Bold)
    Text("Pregled lokalnih evidencija naplate i ulaznih računa. Rokovi su informativni; nijedan zapis nije potvrda predaje Poreznoj upravi.")
    if(!validOib(business.oib))Text("Najprije postavite OIB poslovnog subjekta.")
    else when {
        result==null->LinearProgressIndicator(Modifier.fillMaxWidth())
        result?.isFailure==true->Text("Evidencije nije moguće provjeriti. Podaci nisu izmijenjeni.")
        else->result?.getOrThrow()?.let{report->
            Panel{
                Text("Naplate",fontWeight=FontWeight.Bold)
                Text("Pripremljeni DEMO događaji: "+report.payments)
                Text("Iznos: "+euro(ReceiptRules.amount(report.totalCents)))
                Text("Pripreme s proteklim nominalnim rokom: "+report.pastDue)
                Text("Predaja nije potvrđena.")
                report.months.forEach{row->
                    Text(row.deadline+" · "+row.count+" · "+euro(ReceiptRules.amount(row.cents)))
                }
                OutlinedButton(onClick={onNavigate("Evidencija naplate")},modifier=Modifier.fillMaxWidth()){Text("Otvori evidenciju naplate")}
            }
            Panel{
                Text("Odbijanje ulaznih računa",fontWeight=FontWeight.Bold)
                Text("Lokalno označeni kao odbijeni: "+report.rejected)
                Text("Evidentirani datumi odbijanja: "+report.rejections.size)
                Text("Bez evidentiranog datuma: "+(report.rejected-report.rejections.size))
                report.rejections.forEach{row->
                    Text(row.number+" · "+row.date+" · "+(row.nominalDeadline?.let{"Nominalni rok "+it}?:"Potrebna provjera propisa"))
                }
                Text("Potvrda slanja nije evidentirana. Rok se ne izvodi iz datuma izdavanja računa.")
                OutlinedButton(onClick={onNavigate("eRačuni")},modifier=Modifier.fillMaxWidth()){Text("Otvori ulazne račune")}
            }
            Panel{
                Text("Isporuke bez izdanog eRačuna",fontWeight=FontWeight.Bold)
                Text("Za pripremu prijave potreban je dokaz nastanka poslovnog događaja. Automatska predaja nije omogućena.")
                OutlinedButton(onClick={onNavigate("Računi")},modifier=Modifier.fillMaxWidth()){Text("Otvori račune")}
            }
        }
    }
    OutlinedButton(enabled=result!=null,onClick={reload++},modifier=Modifier.fillMaxWidth()){Text("Osvježi evidenciju")}
}

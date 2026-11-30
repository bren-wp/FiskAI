package hr.brendigo.fiskai

import java.math.BigDecimal
import org.json.JSONArray
import org.json.JSONObject

/** Draft for existing server PriceLists API. Never invents missing prices or publishes automatically. */
internal object PriceListPreparation {
    private fun text(s:String):String {
        require(s.toByteArray(Charsets.UTF_8).size<=2000&&s.none{it.isISOControl()}&&!s.trimStart().matches(Regex("^[=+@-].*")))
        return s
    }
    private fun money(v:BigDecimal):String=v.setScale(2).toPlainString().also{require(it.matches(Regex("(0|[1-9][0-9]{0,9})\\.[0-9]{2}")))}
    fun prepare(owner:String,site:String,location:String,services:Boolean,products:List<Product>):String {
        require(validOib(owner)&&site.matches(Regex("[A-Za-z0-9_-]{1,64}")))
        val loc=if(site=="ZA_SVA_PRODAJNA_MJESTA")site else location
        require(loc.matches(Regex("[\\p{L}\\p{N}_ -]{1,100}")))
        val selected=products.filter{!it.archived&&it.service==services}
        require(selected.isNotEmpty()&&selected.size<=10000&&selected.map{it.id}.distinct().size==selected.size)
        val rows=JSONArray()
        selected.sortedBy{it.id}.forEach{p->
            val price=requireNotNull(p.retail)
            val base=requireNotNull(price.base)
            require(p.name.isNotBlank()&&price.referenceDate.isNotBlank()&&price.evidence.isNotBlank())
            ReceiptRules.date(price.referenceDate)
            val row=JSONObject().put("naziv",text(p.name)).put("maloprodajna_cijena",money(price.gross))
                .put("poseban_oblik_prodaje",price.special).put("bazna_cijena",money(base))
            if(!services)row.put("sifra",text(p.code))
            rows.put(row)
        }
        return JSONObject().put("site",site).put("kind",if(services)"USLUGE" else "ROBA").put("identifier",owner)
            .put("location",loc).put("rows",rows).toString(2)
    }
}

package hr.brendigo.fiskai

import org.w3c.dom.Element

/** Restricted CAMT.053.001.08 booking-entry import.
 * No assumed invoice allocation, balance reconciliation or conversion of reversals. */
internal object CamtStatement {
    private const val NS="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08"
    private fun children(e:Element,name:String):List<Element> =
        (0 until e.childNodes.length).mapNotNull{e.childNodes.item(it) as? Element}
            .filter{it.namespaceURI==NS&&it.localName==name}
    private fun one(e:Element,name:String)=children(e,name).single()
    private fun optional(e:Element,name:String):Element? {
        val found=children(e,name);require(found.size<=1);return found.singleOrNull()
    }
    private fun value(e:Element,max:Int):String {
        require((0 until e.childNodes.length).none{e.childNodes.item(it) is Element})
        return ReceiptRules.text(e.textContent,max)
    }
    private fun value(e:Element,name:String,max:Int)=value(one(e,name),max)

    fun parse(bytes:ByteArray,owner:String,iban:String):List<BankEvidence> {
        require(validOib(owner))
        val expected=ReceiptRules.account(iban)
        val root=RestrictedXml.parse(bytes,ReceiptRules.MAX_BYTES).documentElement
        require(root.namespaceURI==NS&&root.localName=="Document")
        val statements=children(one(root,"BkToCstmrStmt"),"Stmt")
        require(statements.isNotEmpty())
        val result=mutableListOf<BankEvidence>()
        for(stmt in statements) {
            val acct=one(stmt,"Acct")
            require(ReceiptRules.account(value(one(acct,"Id"),"IBAN",34))==expected)
            optional(acct,"Ccy")?.let{require(value(it,3)=="EUR")}
            for(entry in children(stmt,"Ntry")) {
                require(result.size<ReceiptRules.MAX_ROWS)
                require(value(one(entry,"Sts"),"Cd",4)=="BOOK")
                // Reversals require explicit correction semantics, not an ordinary receipt.
                optional(entry,"RvslInd")?.let{require(value(it,5) in setOf("false","0"))}
                val amount=one(entry,"Amt")
                require(amount.getAttribute("Ccy")=="EUR")
                val decimal=value(amount,16)
                require(decimal.matches(Regex("[0-9]{1,10}(\\.[0-9]{1,2})?")))
                val cents=ReceiptRules.cents(decimal)
                require(cents>0)
                val signed=when(value(entry,"CdtDbtInd",4)){
                    "CRDT"->cents
                    "DBIT"->-cents
                    else->error("Unsupported direction")
                }
                val booking=value(one(entry,"BookgDt"),"Dt",10)
                val reference=value(entry,"AcctSvcrRef",35)
                require(reference.uppercase(java.util.Locale.ROOT) !in setOf("NOTPROVIDED","NONREF","UNKNOWN","N/A"))
                // Do not infer individual transactions from a grouped bank entry.
                val details=children(entry,"NtryDtls")
                require(details.size<=1)
                val tx=details.flatMap{children(it,"TxDtls")}
                require(tx.size<=1)
                details.singleOrNull()?.let{d->
                    optional(d,"Btch")?.let{batch->
                        optional(batch,"NbOfTxs")?.let{require(value(it,15)=="1")}
                    }
                }
                val description=optional(entry,"AddtlNtryInf")?.let{value(it,512)}
                    ?: "Bankovna stavka "+reference
                result.add(ReceiptRules.bank(owner,expected,reference,booking,signed,description))
            }
        }
        require(result.isNotEmpty()&&result.map{it.id}.distinct().size==result.size)
        return result
    }
}

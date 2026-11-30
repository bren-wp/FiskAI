#!/usr/bin/env python3
"""Generate evidence from completed CI dependencies; not production acceptance."""
import hashlib
import json
import os
import pathlib
import re
import sys

def main():
    root=pathlib.Path(__file__).resolve().parents[1]
    dist=pathlib.Path(sys.argv[1])
    sha=os.environ['GITHUB_SHA'];run=os.environ['GITHUB_RUN_ID']
    if not re.fullmatch(r'[0-9a-f]{40}',sha) or not re.fullmatch(r'[0-9]+',run):
        raise ValueError('Invalid CI identity')
    def read(name):return json.loads((dist/name).read_text(encoding='utf-8'))
    def write(name,obj):(dist/name).write_text(json.dumps(obj,indent=2,ensure_ascii=False)+'\n',encoding='utf-8')
    runtime=read('FiskAI-android.cdx.json')
    audit=read('FiskAI-runtime-osv.json')
    build=read('FiskAI-build.cdx.json')
    mysql=read('FiskAI-server-dependencies-mysql.json')
    maria=read('FiskAI-server-dependencies-mariadb.json')
    if runtime.get('bomFormat')!='CycloneDX' or build.get('bomFormat')!='CycloneDX' or not build.get('components'):
        raise ValueError('Missing resolved dependency evidence')
    if audit.get('affectedPackageCount')!=0 or audit.get('sbomSha256')!=hashlib.sha256((dist/'FiskAI-android.cdx.json').read_bytes()).hexdigest():
        raise ValueError('Unverified runtime audit')
    if not mysql.get('extensions') or not maria.get('extensions') or 'MariaDB' not in maria.get('database',''):
        raise ValueError('Missing database matrix inventory')
    write('FiskAI-test-report.json',{'commit':sha,'workflowRunId':run,
        'scope':'Technical candidate CI, not production acceptance',
        'requiredJobsPassed':['web/mysql','web/mariadb','device/emulator','package'],
        'evidence':['FiskAI-screenshots.zip','FiskAI-room-schema.json','FiskAI-runtime-osv.json'],
        'productionAcceptance':False})
    write('FiskAI-security-audit.json',{'commit':sha,'workflowRunId':run,
        'scope':'Resolved Android runtime OSV advisory matching and build inventory',
        'runtimePackages':audit['packageCount'],'runtimeAffectedPackages':audit['affectedPackageCount'],
        'buildComponents':len(build['components']),'completeSecurityAudit':False,
        'notCovered':['full build-tool SCA','server SCA','manual penetration test','dead code','semantic clones']})
    legal=(root/'docs/COMPLIANCE.md').read_text(encoding='utf-8')
    (dist/'FiskAI-legal-compliance.md').write_text('# Evidencija pravne provjere (tehnički kandidat)\n\nCommit: '+sha+
        '\n\nNije potvrda produkcijske zakonske usklađenosti. Potrebna je zasebna stručna i operativna verifikacija.\n\n'+legal,encoding='utf-8')
if __name__=='__main__':main()

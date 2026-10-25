#!/usr/bin/env python3
# Éprouve chaque garde en panne : applique une mutation, lance la suite, la retire.
# python3 outils/mutants.py tests/mutations/serveur.json ["commande de test"]
# « VIVANT » = aucune mutation ne fait tomber de contrôle : le garde n'est pas tenu.
import subprocess, sys, re, json
import os
R=os.environ.get("RACINE") or os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
R=R.rstrip("/")+"/"
muts=json.load(open(sys.argv[1]))
for nom,(f,a,b) in muts.items():
    p=R+f; s=open(p).read()
    if a not in s: print('ABSENT',nom); continue
    open(p,'w').write(s.replace(a,b,1))
    try:
        cmd=sys.argv[2] if len(sys.argv)>2 else 'php tests/run.php 2>/dev/null'
        out=subprocess.run(cmd,shell=True,cwd=R,capture_output=True,text=True,errors="replace").stdout
        fails=[l.strip()[:90] for l in out.splitlines() if 'FAIL' in l or l.strip().startswith('not ok')]
        print(('OK  ' if fails else 'VIVANT'),nom,len(fails),fails[:2])
    finally:
        open(p,'w').write(s)

# Copia para a app os arquivos do capítulo. Usado por reproduzir.sh e
# testar.sh.
mkdir -p app/app/Jobs/Probes app/app/Models app/app/Services \
  app/app/Console/Commands
cp Models/*.php app/app/Models/
cp Services/*.php app/app/Services/
cp Jobs/*.php app/app/Jobs/
cp Console/Commands/*.php app/app/Console/Commands/
cp Providers/*.php app/app/Providers/
cp tests/ProbeServiceProvider.php app/app/Providers/
cp tests/Probes/*.php app/app/Jobs/Probes/
cp config/*.php app/config/
cp migrations/*.php app/database/migrations/
touch app/database/cap09.sqlite
grep -q ProbeServiceProvider app/bootstrap/providers.php ||
  sed -i 's/^];/    App\\Providers\\ProbeServiceProvider::class,\n];/' \
    app/bootstrap/providers.php

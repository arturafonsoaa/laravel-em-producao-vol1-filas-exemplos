<!DOCTYPE html>
<html lang="pt-BR">
<body>
    {{-- Conteúdo escrito pela equipe no painel, não vem de usuários. --}}
    {!! $newsletter->body_html !!}

    <hr>
    <p style="font-size: 12px; color: #666;">
        Você recebeu este e-mail porque assinou nossa newsletter.
        <a href="{{ $unsubscribeUrl }}">Cancelar inscrição</a>
    </p>
</body>
</html>

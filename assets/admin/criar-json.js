/**
 * Tela "Criar JSON": gera o arquivo em lotes pela REST interna.
 * O servidor sabe onde parou; aqui só se pede o próximo lote.
 * Dados vindos do PHP em window.icampJson.
 */
( function () {
	'use strict';

	var cfg = window.icampJson;
	var escolha = document.getElementById( 'icamp-json-escolha' );
	if ( ! cfg || ! escolha ) {
		return;
	}

	var t = cfg.textos;
	var resumo = document.getElementById( 'icamp-json-resumo' );
	var andamento = document.getElementById( 'icamp-json-andamento' );
	var resultado = document.getElementById( 'icamp-json-resultado' );
	var ciente = document.getElementById( 'icamp-json-ciente' );
	var lixeira = document.getElementById( 'icamp-json-lixeira' );
	var criar = document.getElementById( 'icamp-json-criar' );
	var numero = document.getElementById( 'icamp-json-n' );
	var baixar = document.getElementById( 'icamp-json-baixar' );
	var status = andamento.querySelector( '.icamp-status' );
	var barra = andamento.querySelector( '.icamp-barra' );
	var codigo = resultado.querySelector( '.icamp-json-codigo' );
	var copiado = resultado.querySelector( '.icamp-json-copiado' );
	var estado = null;
	var gerando = false;
	var parar = false;
	var pedido = 0;

	function formatar( texto ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return texto.replace( /%(\d+\$)?s/g, function ( _, pos ) {
			return String( pos ? args[ parseInt( pos, 10 ) - 1 ] : args[ i++ ] );
		} );
	}

	function num( n ) {
		return Number( n ).toLocaleString( 'pt-BR' );
	}

	function chamar( metodo, rota, corpo ) {
		var cabecalhos = { 'X-WP-Nonce': cfg.nonce };
		if ( corpo ) {
			cabecalhos[ 'Content-Type' ] = 'application/json';
		}
		// Alguns servidores bloqueiam DELETE; o WordPress aceita este cabeçalho.
		if ( metodo === 'DELETE' ) {
			cabecalhos[ 'X-HTTP-Method-Override' ] = 'DELETE';
			metodo = 'POST';
		}
		return fetch( cfg.rest + rota, {
			method: metodo,
			credentials: 'same-origin',
			cache: 'no-store',
			headers: cabecalhos,
			body: corpo ? JSON.stringify( corpo ) : undefined
		} ).then( function ( r ) {
			return r.json().catch( function () {
				throw new Error( r.status + ' ' + r.statusText );
			} ).then( function ( dados ) {
				if ( ! r.ok ) {
					throw new Error( ( dados && dados.message ) || r.status + ' ' + r.statusText );
				}
				return dados;
			} );
		} );
	}

	function botao( onde, acao ) {
		return onde.querySelector( '[data-acao="' + acao + '"]' );
	}

	function mostrar( etapa, focar ) {
		[ escolha, andamento, resultado ].forEach( function ( e ) {
			e.hidden = e !== etapa;
		} );
		if ( focar ) {
			etapa.querySelector( 'h2' ).focus();
		}
	}

	/* 1 e 2. Escolha, resumo e ciência. */

	function origemEscolhida() {
		var radio = escolha.querySelector( 'input[name=origem]:checked' );
		return radio ? radio.value : '';
	}

	function seletor( origem ) {
		return escolha.querySelector( 'select[data-origem="' + origem + '"]' );
	}

	function atualizarResumo() {
		var origem = origemEscolhida();
		resumo.hidden = ! origem;
		escolha.querySelectorAll( '.icamp-cartao' ).forEach( function ( c ) {
			c.classList.toggle( 'icamp-escolhido', c.querySelector( 'input' ).checked );
		} );
		if ( ! origem ) {
			return;
		}

		var opcao = seletor( origem ).selectedOptions[ 0 ];
		var naLixeira = parseInt( opcao.getAttribute( 'data-lixeira' ), 10 );
		var linha = resumo.querySelector( '.icamp-json-lixeira' );
		linha.hidden = naLixeira === 0;
		linha.querySelector( 'span' ).textContent = formatar( t.lixeira, num( naLixeira ) );
		if ( naLixeira === 0 ) {
			lixeira.checked = false;
		}

		var total = parseInt( opcao.getAttribute( 'data-total' ), 10 ) + ( lixeira.checked ? naLixeira : 0 );
		resumo.querySelector( '.icamp-json-quantidade' ).textContent = formatar( t.resumo, num( total ), cfg.origens[ origem ], opcao.textContent.trim().replace( /\s*\([^()]*\)$/, '' ) );
		resumo.querySelectorAll( '[data-alerta]' ).forEach( function ( p ) {
			p.hidden = p.getAttribute( 'data-alerta' ) !== origem;
		} );
		criar.disabled = ! ciente.checked || total === 0;
	}

	escolha.addEventListener( 'change', function ( e ) {
		// Mudar a edição escolhe o cartão dela; mudar a escolha pede nova confirmação.
		if ( e.target.hasAttribute( 'data-origem' ) ) {
			document.getElementById( 'icamp-json-' + e.target.getAttribute( 'data-origem' ) ).checked = true;
		}
		if ( e.target !== ciente ) {
			ciente.checked = false;
		}
		atualizarResumo();
	} );

	escolha.addEventListener( 'submit', function ( e ) {
		e.preventDefault();
		if ( gerando || ! ciente.checked ) {
			return;
		}
		var erro = escolha.querySelector( '.icamp-json-erro' );
		var origem = origemEscolhida();
		erro.textContent = '';
		criar.disabled = true;
		chamar( 'POST', 'exportacao', {
			origem: origem,
			edicao: seletor( origem ).value,
			lixeira: lixeira.checked,
			ciente: ciente.checked
		} ).then( function ( r ) {
			ciente.checked = false;
			estado = r;
			mostrar( andamento, true );
			gerar();
		} ).catch( function ( falha ) {
			erro.textContent = falha.message;
			criar.disabled = false;
		} );
	} );

	/* 3. Andamento. */

	function atualizarBarra( etapa ) {
		var pct = Math.floor( ( estado.feitos / estado.total ) * 100 );
		andamento.querySelector( '.icamp-json-origem' ).textContent = cfg.origens[ estado.origem ] + ' · ' + estado.edicao;
		barra.setAttribute( 'aria-valuenow', pct );
		barra.firstElementChild.style.width = pct + '%';
		barra.firstElementChild.textContent = pct + '%';
		status.textContent = formatar( t.progresso, num( estado.feitos ), num( estado.total ) ) + ' ' + etapa;
	}

	function pausar( etapa, rotulo, erro ) {
		gerando = false;
		atualizarBarra( etapa );
		andamento.classList.toggle( 'icamp-erro', erro );
		botao( andamento, 'cancelar' ).hidden = true;
		botao( andamento, 'apagar' ).hidden = false;
		botao( andamento, 'continuar' ).hidden = false;
		botao( andamento, 'continuar' ).textContent = rotulo;
		botao( andamento, 'continuar' ).focus();
	}

	function gerar() {
		gerando = true;
		parar = false;
		andamento.classList.remove( 'icamp-erro' );
		botao( andamento, 'cancelar' ).hidden = false;
		botao( andamento, 'cancelar' ).disabled = false;
		botao( andamento, 'apagar' ).hidden = true;
		botao( andamento, 'continuar' ).hidden = true;

		( function proximo() {
			atualizarBarra( estado.total - estado.feitos <= cfg.lote ? t.finalizando : t.gravando );
			chamar( 'POST', 'exportacao/lote' ).then( function ( r ) {
				estado = r;
				if ( r.pronto ) {
					gerando = false;
					exibirResultado( true );
				} else if ( parar ) {
					pausar( t.cancelado, t.retomar, false );
				} else {
					proximo();
				}
			} ).catch( function ( falha ) {
				pausar( t.erro + ' ' + falha.message, t.tentar, true );
			} );
		} )();
	}

	/* 4. Resultado. */

	function linha( rotulo, banco, arquivo ) {
		var tr = document.createElement( 'tr' );
		var th = document.createElement( 'th' );
		var td = document.createElement( 'td' );
		th.scope = 'row';
		th.textContent = rotulo;
		td.textContent = banco === null ? arquivo : formatar( t.comparar, num( banco ), num( arquivo ) );
		if ( banco !== null ) {
			td.className = banco === arquivo ? 'icamp-ok' : 'icamp-alerta';
			td.textContent += banco === arquivo ? ' ✓' : ' ✗';
		}
		tr.appendChild( th );
		tr.appendChild( td );
		return tr;
	}

	function exibirResultado( focar ) {
		var tabela = resultado.querySelector( 'tbody' );
		var veredito = resultado.querySelector( '.icamp-json-veredito' );
		var avisos = resultado.querySelector( '.icamp-json-avisos' );
		var lista = avisos.querySelector( 'ul' );
		var igual = estado.banco.registros === estado.registros && estado.banco.campos === estado.campos;

		tabela.textContent = '';
		[
			linha( t.campanhas, null, cfg.origens[ estado.origem ] + ' · ' + estado.edicao ),
			linha( t.registros, estado.banco.registros, estado.registros ),
			linha( t.campos, estado.banco.campos, estado.campos ),
			linha( t.arquivos, null, num( estado.arquivos ) ),
			linha( t.links, null, num( estado.links ) ),
			linha( t.avisos, null, num( estado.num_avisos ) ),
			linha( t.tamanho, null, estado.tamanho + ' (' + num( estado.bytes ) + ' bytes)' ),
			linha( 'SHA-256', null, estado.sha256 )
		].forEach( function ( tr ) {
			tabela.appendChild( tr );
		} );

		veredito.textContent = igual ? t.igual : t.diferente;
		veredito.className = 'icamp-json-veredito ' + ( igual ? 'icamp-ok' : 'icamp-alerta' );

		avisos.hidden = estado.num_avisos === 0;
		avisos.querySelector( 'summary' ).textContent = formatar( t.verAvisos, num( estado.num_avisos ) );
		lista.textContent = '';
		estado.avisos.concat( estado.num_avisos > estado.avisos.length ? [ formatar( t.maisAvisos, num( estado.num_avisos - estado.avisos.length ) ) ] : [] ).forEach( function ( aviso ) {
			var li = document.createElement( 'li' );
			li.textContent = aviso;
			lista.appendChild( li );
		} );

		resultado.querySelector( '.icamp-json-prazo' ).textContent = formatar( t.prazo, estado.apagar_apos );
		resultado.querySelector( '.icamp-json-de' ).textContent = formatar( t.de, num( estado.registros ) );
		numero.max = estado.registros;
		numero.value = 1;
		disponivel( true );
		mostrar( resultado, focar );
		exibirExemplo();
	}

	// Com o arquivo apagado do servidor, só o resumo continua na tela.
	function disponivel( sim ) {
		baixar.hidden = ! sim;
		resultado.querySelector( '.icamp-json-exemplo' ).hidden = ! sim;
		if ( ! sim ) {
			codigo.textContent = '';
		}
	}

	function apagado( mensagem ) {
		var veredito = resultado.querySelector( '.icamp-json-veredito' );
		disponivel( false );
		veredito.className = 'icamp-json-veredito';
		veredito.textContent = mensagem;
		botao( resultado, 'novo' ).focus();
	}

	function exibirExemplo() {
		var n = Math.min( estado.registros, Math.max( 1, parseInt( numero.value, 10 ) || 1 ) );
		var meu = ++pedido;
		numero.value = n;
		copiado.textContent = '';
		botao( resultado, 'anterior' ).disabled = n <= 1;
		botao( resultado, 'proximo' ).disabled = n >= estado.registros;
		chamar( 'GET', 'exportacao/registro' + ( cfg.rest.indexOf( '?' ) === -1 ? '?' : '&' ) + 'n=' + ( n - 1 ) ).then( function ( r ) {
			if ( meu === pedido ) {
				codigo.textContent = JSON.stringify( JSON.parse( r.json ), null, 2 );
				codigo.scrollTop = 0;
			}
		} ).catch( function ( falha ) {
			if ( meu === pedido ) {
				codigo.textContent = falha.message;
			}
		} );
	}

	function copiar() {
		var pronto = function () {
			copiado.textContent = t.copiado;
		};
		var selecionar = function () {
			var faixa = document.createRange();
			faixa.selectNodeContents( codigo );
			window.getSelection().removeAllRanges();
			window.getSelection().addRange( faixa );
			copiado.textContent = t.selecionado;
		};
		// A área de transferência só existe em HTTPS (ou localhost).
		if ( navigator.clipboard ) {
			navigator.clipboard.writeText( codigo.textContent ).then( pronto, selecionar );
		} else {
			selecionar();
		}
	}

	numero.addEventListener( 'change', exibirExemplo );

	// O navegador não avisa quando o download termina: pergunta ao servidor.
	baixar.addEventListener( 'submit', function () {
		var tentativas = 0;
		var baixado = estado;
		( function verificar() {
			window.setTimeout( function () {
				if ( estado !== baixado ) {
					return; // Outra geração começou.
				}
				chamar( 'GET', 'exportacao' ).then( function ( r ) {
					if ( r.estado === null && estado === baixado ) {
						apagado( t.baixado );
					} else if ( ++tentativas < 60 ) {
						verificar();
					}
				} ).catch( function () {} );
			}, 2000 );
		} )();
	} );

	document.querySelector( '.icamp-json' ).addEventListener( 'click', function ( e ) {
		var alvo = e.target.closest( '[data-acao]' );
		var acao = alvo ? alvo.getAttribute( 'data-acao' ) : '';

		if ( acao === 'cancelar' ) {
			parar = true;
			alvo.disabled = true;
			status.textContent = t.cancelando;
		} else if ( acao === 'continuar' ) {
			gerar();
		} else if ( acao === 'apagar' ) {
			if ( ! window.confirm( t.confirmarApagar ) ) {
				return;
			}
			chamar( 'DELETE', 'exportacao' ).then( function () {
				if ( estado.pronto ) {
					apagado( t.apagado );
				} else {
					atualizarResumo();
					mostrar( escolha, true );
				}
			} ).catch( function ( falha ) {
				window.alert( falha.message );
			} );
		} else if ( acao === 'anterior' || acao === 'proximo' ) {
			numero.value = parseInt( numero.value, 10 ) + ( acao === 'proximo' ? 1 : -1 );
			exibirExemplo();
		} else if ( acao === 'copiar' ) {
			copiar();
		} else if ( acao === 'novo' ) {
			atualizarResumo();
			mostrar( escolha, true );
		}
	} );

	window.addEventListener( 'beforeunload', function ( e ) {
		if ( gerando ) {
			e.preventDefault();
		}
	} );

	// Geração deixada no meio, ou pronta e ainda não baixada.
	estado = cfg.estado;
	if ( ! estado ) {
		mostrar( escolha, false );
		atualizarResumo();
	} else if ( estado.pronto ) {
		exibirResultado( false );
	} else {
		mostrar( andamento, false );
		pausar( t.cancelado, t.retomar, false );
	}
}() );

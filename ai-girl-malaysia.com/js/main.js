(()=>{
    // 公共登录表单共用免密和社交入口，脚本路径跟随当前站点前缀。
    window.LiveLoginGateway = true
    if (!window.LiveLogin) window.LiveLogin = { open: function (request) {
        window.__liveLoginRequest = request || {}
        return true
    } }
    if (!document.getElementById('live-login-gateway-script') && !window.__liveLoginGatewayLoaded) {
        var gatewayScript = document.createElement('script')
        gatewayScript.id = 'live-login-gateway-script'
        var mainScriptUrl = document.currentScript && document.currentScript.src
            ? document.currentScript.src : new URL('./js/main.js', location.href).href
        gatewayScript.src = new URL('./login-gateway.js?v=20261208login1', mainScriptUrl).href
        gatewayScript.onerror = function () {
            var queued = window.__liveLoginRequest
            delete window.__liveLoginRequest
            window.LiveLogin = { open: function (request) {
                var params = new URLSearchParams({ mode: request && request.mode === 'signup' ? 'signup' : 'signin',
                    redirect: request && request.redirect || location.pathname + location.search })
                location.assign('/ai/Login.html?' + params.toString())
                return true
            } }
            if (queued && !/\/Login\.html$/i.test(location.pathname)) window.LiveLogin.open(queued)
        }
        document.head.appendChild(gatewayScript)
    }
    var cacheTemplate = ''
    var base = '/api/live'
    var isSubmittingValue = false;
    // 注册邮箱验证码开关（后台 lp_platform_config.ai_register_email_verify）
    var emailVerifyRequired = false
    var registerConfigPending = false

    // 独立找回密码弹窗，兼容登录页和异步挂载的公共登录表单。
    function ensurePasswordResetEntry() {
        var $button = $('#signin-btn')
        if (!$button.length || $('#forgot-password-link').length) return
        $('<button type="button" id="forgot-password-link">Forgot password?</button>')
            .css({ display: 'block', margin: '8px 0 16px auto', background: 'none', border: 0,
                color: '#E75275', fontSize: '13px', cursor: 'pointer' }).insertBefore($button)
    }

    function openPasswordReset(email) {
        var dialog = document.getElementById('password-reset-dialog')
        if (!dialog) {
            var style = document.createElement('style')
            style.textContent = '#password-reset-dialog{box-sizing:border-box;width:min(420px,92vw);max-height:90vh;' +
                'margin:auto;padding:28px;border:1px solid #383838;border-radius:16px;background:#191919;color:#eee;' +
                'font-family:inherit;overflow:auto}#password-reset-dialog::backdrop{background:rgba(0,0,0,.7)}' +
                '#password-reset-dialog h2{font-size:24px;margin:0 0 8px}' +
                '#password-reset-dialog p{font-size:13px;color:#aaa;margin:0 0 22px;line-height:1.6}' +
                '#password-reset-dialog label{display:block;margin-bottom:16px;font-size:13px}' +
                '#password-reset-dialog input{box-sizing:border-box;width:100%;margin-top:7px;padding:12px;' +
                'border:1px solid #404040;border-radius:9px;background:#252525;color:#eee;font:inherit}' +
                '#password-reset-dialog input:focus{outline:2px solid #E75275;outline-offset:1px}' +
                '#password-reset-dialog button{font:inherit;cursor:pointer}' +
                '#password-reset-dialog button:disabled{opacity:.5;cursor:not-allowed}' +
                '#password-reset-dialog .reset-submit{width:100%;padding:13px;border:0;border-radius:9px;' +
                'background:#E75275;color:white;font-weight:600}' +
                '#password-reset-dialog .reset-close{float:right;background:none;border:0;color:#aaa;font-size:24px}' +
                '#password-reset-dialog .reset-code-row{display:flex;align-items:end;gap:8px}' +
                '#password-reset-dialog .reset-send{flex-shrink:0;padding:12px 10px;border:1px solid #E75275;' +
                'border-radius:9px;background:none;color:#E75275}' +
                '#password-reset-status{margin:12px 0;font-size:13px;color:#eee;line-height:1.5}'
            document.head.appendChild(style)
            dialog = document.createElement('dialog')
            dialog.id = 'password-reset-dialog'
            dialog.setAttribute('aria-labelledby', 'password-reset-title')
            dialog.innerHTML = '<button type="button" class="reset-close" aria-label="Close">&times;</button>' +
                '<h2 id="password-reset-title">Reset password</h2>' +
                '<p>Enter your registered email to receive a verification code.</p>' +
                '<form id="password-reset-form">' +
                '<label>Email<input name="email" type="email" autocomplete="email" required maxlength="255"></label>' +
                '<label>Email code<div class="reset-code-row"><input name="code" inputmode="numeric" ' +
                'autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required>' +
                '<button type="button" class="reset-send">Send code</button></div></label>' +
                '<label>New password<input name="password" type="password" autocomplete="new-password" ' +
                'minlength="6" maxlength="20" required placeholder="6-20 characters"></label>' +
                '<label>Confirm password<input name="confirmation" type="password" autocomplete="new-password" ' +
                'minlength="6" maxlength="20" required></label>' +
                '<div id="password-reset-status" role="status" aria-live="polite"></div>' +
                '<button type="submit" class="reset-submit">Reset password</button></form>'
            document.body.appendChild(dialog)
            dialog.querySelector('.reset-close').onclick = function () { dialog.close() }
            dialog.addEventListener('close', function () {
                dialog.querySelector('[name=password]').value = ''
                dialog.querySelector('[name=confirmation]').value = ''
                dialog.querySelector('[name=code]').value = ''
            })
        }
        dialog.querySelector('[name=email]').value = email || ''
        if (!dialog.open) dialog.showModal()
    }
    window.liveOpenPasswordReset = openPasswordReset
    $(document).on('click', '#forgot-password-link', function () {
        openPasswordReset($('#user_email').val())
    })

    function resetStatus(message) { $('#password-reset-status').text(message) }
    $(document).on('click', '#password-reset-dialog .reset-send', function () {
        var $button = $(this)
        if ($button.prop('disabled')) return
        var input = document.querySelector('#password-reset-form [name=email]')
        if (!input.reportValidity()) return
        $button.prop('disabled', true).text('Sending...')
        $.ajax({ url: base + '/sendPasswordResetCode', method: 'POST', dataType: 'json',
            data: { email: $.trim(input.value) } }).done(function (res) {
                if (!res || res.code !== '00000') {
                    resetStatus((res && res.msg) || 'Unable to send code. Please try again.')
                    $button.prop('disabled', false).text('Send code')
                    return
                }
                resetStatus(res.msg || 'Request received. A reset code is sent only to an active account on this site. If no email arrives, check the address and spam folder or contact support.')
                var left = 60
                $button.text(left + 's')
                var timer = setInterval(function () {
                    left--
                    $button.text(left > 0 ? left + 's' : 'Send code')
                    if (left <= 0) { clearInterval(timer); $button.prop('disabled', false) }
                }, 1000)
            }).fail(function () {
                resetStatus('Network error. Please try again.')
                $button.prop('disabled', false).text('Send code')
            })
    })
    $(document).on('submit', '#password-reset-form', function (event) {
        event.preventDefault()
        var form = this
        var $button = $(form).find('.reset-submit')
        if ($button.prop('disabled')) return
        if (form.elements.password.value !== form.elements.confirmation.value) {
            resetStatus('Passwords do not match.')
            return
        }
        $button.prop('disabled', true).text('Resetting...')
        $.ajax({ url: base + '/resetPassword', method: 'POST', dataType: 'json',
            data: { email: $.trim(form.elements.email.value), code: form.elements.code.value,
                password: form.elements.password.value } }).done(function (res) {
                if (res && res.code === '00000') {
                    localStorage.removeItem('live_access_token')
                    localStorage.removeItem('live_refresh_token')
                    form.reset()
                    resetStatus('Password reset successfully. Close this window and sign in with your new password.')
                } else { resetStatus((res && res.msg) || 'Unable to reset password. Please try again.') }
            }).fail(function () { resetStatus('Network error. Please try again.') })
            .always(function () { $button.prop('disabled', false).text('Reset password') })
    })
    $(function () {
        ensurePasswordResetEntry()
        new MutationObserver(ensurePasswordResetEntry).observe(document.body, { childList: true, subtree: true })
    })

    // 订阅促销位：已是会员的用户不该再看到促销（顶栏 "Subscribe 75% OFF" 与首充横幅）
    var VIP_PROMO_SEL = '.nav-zk, a.w-full.h-14.cursor-pointer.z-10'
    var vipChecked = false
    var isVipUser = false

    function applyVipPromo(){
        if(!vipChecked) return
        if(isVipUser) $(VIP_PROMO_SEL).css('display', 'none')
    }

    function checkVipStatus(token){
        if(vipChecked || !token) return
        fetch('/api/vip/status', { headers: { Authorization: 'Bearer ' + token } })
            .then(function(r){ return r.json() })
            .then(function(d){
                var ok = d && (d.code === '00000' || d.code === 1)
                var data = (ok && d.data) ? d.data : {}
                isVipUser = !!data.is_vip
                vipChecked = true
                // 暴露给其它脚本：内容去模糊、聊天额度提示等
                window.LIVE_VIP = data
                document.dispatchEvent(new CustomEvent('live:vip', { detail: data }))
                applyVipPromo()
            })
            .catch(function(){ /* 拉取失败则保持原样，不影响页面 */ })
    }

    // 顶栏 tokens 余额胶囊：右上角新版导航形态，余额取用户真实代币数
    // 走全站单飞（window.FyUserInfo），避免和 shell-new / welcome-bonus 重复打同一接口触发 429
    function loadTokenBalance(token){
        if(!token) return
        var done = function(d){
            if(!d) return
            var money = (d.money != null ? d.money : d.diamond_balance) || 0
            $('[data-target="user-token-balance"]').text(money)
        }
        if (window.FyUserInfo && window.FyUserInfo.get) {
            window.FyUserInfo.get().then(done).catch(function(){ /* 拉取失败保持 0，不影响页面 */ })
            return
        }
        fetch('/api/live/userInfo', { method: 'POST', headers: { token: token } })
            .then(function(r){ return r.json() })
            .then(function(d){
                if(!d || (d.code !== 1 && d.code !== '00000')) return
                done(d.data)
            })
            .catch(function(){ /* 拉取失败保持 0，不影响页面 */ })
    }

    /* 会话落地：access_token / refresh_token / 到期时间 一起存。
       旧代码只存了 access_token，2 小时过期后无法续期，只能重新登录 */
    function saveSession(data) {
        if (window.LiveAuth) { LiveAuth.save(data, true); return }
        if (data && data.access_token) { localStorage.setItem('live_access_token', data.access_token) }
    }

    function clearSession() {
        if (window.LiveAuth) { LiveAuth.clear(); return }
        localStorage.removeItem('live_access_token')
        localStorage.removeItem('live_user_info')
    }

    function initMain() {
        var token = localStorage.getItem('live_access_token')
        var usercode = localStorage.getItem('code')

        if(usercode){
            $('#user_code_registration').val(usercode) 
        }
         
        if(token) {
            $('#sign-in-modal').css('display', 'none')
            $('#user-setting').css('display', 'flex')
            $('.user-login').css('display', 'none')
            // 已登录：隐藏顶栏 Register / Login（顶栏与侧栏两处）
            $('.pc-rg-login').hide()
            $('.login-pf').css('display', 'block')
            checkVipStatus(token)
            loadTokenBalance(token)
            applyVipPromo()
        } else {
            $('.user-login').css('display', 'flex')
            $('.pc-rg-login').css('display', 'flex')
            $('#user-setting').css('display', 'none')
        }
        cacheTemplate = $('#profilesLayout').html();
        getChannelType()
    }

    setTimeout(function() { initMain() }, 100)
    // Turbo 导航后重新初始化
    $(document).on('turbo:load turbo:render', function() { initMain() })

    // 顶栏 tokens 胶囊下拉（新版导航形态，不依赖 Stimulus 控制器）
    $(document).on('click', '#token-chip-button', function(e) {
        e.stopPropagation()
        var $pop = $('#navbar-tokens-dropdown')
        var open = $pop.hasClass('hidden')
        $pop.toggleClass('hidden', !open)
        $('#token-chip-wrap').toggleClass('open', open)
        $(this).attr('aria-expanded', open ? 'true' : 'false')
    })
    $(document).on('click', function(e) {
        if($(e.target).closest('#token-chip-wrap').length) return
        $('#navbar-tokens-dropdown').addClass('hidden')
        $('#token-chip-wrap').removeClass('open')
        $('#token-chip-button').attr('aria-expanded', 'false')
    })
    $(document).on('keydown', function(e) {
        if(e.key !== 'Escape') return
        $('#navbar-tokens-dropdown').addClass('hidden')
        $('#token-chip-wrap').removeClass('open')
        $('#token-chip-button').attr('aria-expanded', 'false')
    })

    // 事件委托：兼容 Turbo Frame 异步加载
    $(document).on('click', '#signup-btn', function(e) {
      e.preventDefault();
      if (this.checkValidity()) { register() }
    })
    $(document).on('click', '#signin-btn', function(e) {
      e.preventDefault();
      if (this.checkValidity()) { login() }
    })
    $(document).on('click', '.logout, #logout', function() {
      clearSession()
      location.reload()
    })

      function handleClick(e3) {
        if (isSubmittingValue) {
          e3.preventDefault();
          return;
        }
        disableSubmitButton();
      }
      function disableSubmitButton() {
        isSubmittingValue = true;
        $('#profiles-layout button[type="submit"]').each(function(){
            $(this).removeClass('bg-[#434343] cursor-not-allowed')
            $(this).addClass('cursor-pointer bg-[#262626]')
            $(this).removeAttr("disabled");
        })
      }
      function addLoaderToButton() {
        
      }
       
      function makeAjaxRequest(method, url, data) {
        var base = '/'
        url = base + url
        headers = headers || {};
        const xhr = new XMLHttpRequest();
        xhr.open(method, url, true);
     
        // 设置自定义headers
        Object.keys(headers).forEach(function(header) {
            xhr.setRequestHeader(header, headers[header]);
        });
     
        xhr.onreadystatechange = function() {
            if (xhr.readyState === 4) {
                if (xhr.status === 200) {
                    console.log(xhr.responseText);
                } else {
                    console.error('Error: ' + xhr.status);
                }
            }
        };
      }
     
      // 邀请码：优先取注册表单里的「invitation Code」，否则用邀请链接带进来的 ?code（存在 localStorage）
      function inviteCode() {
        var code = $('#user_code_registration').val() || ''
        if (!code) {
          try { code = localStorage.getItem('code') || '' } catch (e) { code = '' }
        }
        return code
      }

      function register() {
        const form = new FormData();
        form.append("username", $('#user_username_registration').val());
        form.append("email", $('#user_email_registration').val());
        form.append("password", $('#user_password_registration').val());
        form.append("invite_code", inviteCode());
        // 开启邮箱验证后，必须带上邮箱收到的 6 位验证码
        if (emailVerifyRequired) {
          var emailCode = $.trim($('#email_code_registration').val() || '')
          if (!/^\d{6}$/.test(emailCode)) {
            layer.msg('Please enter the 6-digit email code')
            return
          }
          form.append("code", emailCode)
        }
        // 推广来源归因：来源域名 + 渠道参数（由 tracking.js 首次落地时写入 localStorage）
        var regEventId = ''
        try {
          form.append("reg_domain", localStorage.getItem('reg_domain') || '');
          form.append("reg_channel", localStorage.getItem('reg_channel') || '');
          form.append("reg_px", localStorage.getItem('promo_px') || '');
          form.append("reg_link_name", localStorage.getItem('promo_name') || '');
          form.append("reg_link", localStorage.getItem('promo_l') || '');
          form.append("reg_platform", localStorage.getItem('reg_platform') || '');
          form.append("source_url", location.href);
          // 广告归因明细：广告系列 / 广告组 / 广告（utm_* 与 FB 宏参数，tracking.js 首触记录）
          try {
            var attr = JSON.parse(localStorage.getItem('sugus.attr') || '{}') || {};
            for (var ak in attr) { if (attr[ak]) form.append(ak, attr[ak]); }
          } catch (e2) {}
          // 与服务端 CAPI 回传共用的事件去重 ID
          regEventId = (window.SugusTrack && SugusTrack.newId) ? SugusTrack.newId() : '';
          if (regEventId) form.append("event_id", regEventId);
        } catch (e) {}

        const settings = {
          "async": true,
          "crossDomain": true,
          "url":  base + "/registerFromAi",
          "method": "POST",
          "headers": {},
          "processData": false,
          "contentType": false,
          "mimeType": "multipart/form-data",
          "data": form
        };

        $.ajax(settings).done(function (response) {
          if(typeof(response) === 'string') {
            response = JSON.parse(response)
          }
          var res = response
           if(res.code === "00000") {
            var userinfo = {
              token: res.data.access_token,
              id: res.data.user.id,
              username: res.data.user.nickname,
              avatar: res.data.user.avatar,
              email: res.data.user.email || ''
            }
            localStorage.setItem('live_user_info', JSON.stringify(userinfo))
            saveSession(res.data)
            token = res.data.access_token
            // 转化事件：注册成功（与服务端 CAPI 同一 event_id，FB 自动去重）
            try { if (window.SugusTrack) SugusTrack.event('register', {}, regEventId) } catch (e) {}
           layer.msg('Registration successful')
            setTimeout(() => {
            window.location.replace(backUrl())
            }, 800);
          } else {
           layer.msg(res.msg);  
          }
        }).catch(error => console.error(error))
      }

      function login() {
        const form = new FormData();
        form.append("account", $('#user_email').val());
        form.append("password", $('#user_password').val());
        
        const settings = {
          "async": true,
          "crossDomain": true,
          "url":  base + "/login",
          "method": "POST",
          "headers": {},
          "processData": false,
          "contentType": false,
          "mimeType": "multipart/form-data",
          "data": form
        };

        $.ajax(settings).done(function (response) {
          if(typeof(response) === 'string') {
            response = JSON.parse(response)
          }
          var res = response
           if(res.code === "00000") {
            var userinfo = {
              token: res.data.access_token,
              id: res.data.user.id,
              username: res.data.user.nickname,
              avatar: res.data.user.avatar,
              email: res.data.user.email || ''
            }
            localStorage.setItem('live_user_info', JSON.stringify(userinfo))
            saveSession(res.data)
            token = res.data.access_token
            // 转化事件：登录成功（FB 上报为 Lead）
            try { if (window.SugusTrack) SugusTrack.event('login') } catch (e) {}
           layer.msg('Login successful')
            setTimeout(function() {
            var redirect = getUrlParam(window.location.href, 'redirect')
            if (redirect && redirect !== 'null') {
              window.location.replace(decodeURIComponent(redirect))
            } else {
              window.location.replace(backUrl())
            }
            }, 800);
          } else {
            layer.msg(res.msg)
          }
        }).catch(error => console.error(error))
      }

      function getChannelType(){
        const settings = {
          "async": true,
          "crossDomain": true,
          "url":  base + "/channelType",
          "method": "get",
          "headers": {},
          "processData": false,
          "contentType": false,
          "mimeType": "multipart/form-data",
        };

        $.get(base + "/channelType").then(function (response) {
          if(typeof(response) === 'string') {
            response = JSON.parse(response)
          }
		   // console.log(response.data)
          var res = response
           if(res.code === 1 || res.code === '00000') {
            if(res.data && !Array.isArray(res.data) && typeof(res.data) === 'object') {
              var template = $('#head-template').html();
              if (!template) return
			  // for (var i=0;i<res.data.length;i++)
			  // { 
			      
			  // }
                var rendered = template.replace("{{id}}", res.data.id)
                .replace("{{name}}", res.data.name);
        
                $('#head-btn-group').append(rendered);
            }
            else {
              $.each(res.data, function(index, item) {
                var template = $('#head-template').html();
        
                var rendered = template.replace("{{id}}", item.id)
                .replace("{{name}}", item.name);
        
                $('#head-btn-group').append(rendered);
              });
            }
            changeChannelType()
			 var currentUrl = window.location.href;
			
			 
			 const substringa = "Guys";
			 const substringb = "Anime";
			 const substringc = "Girls";
			  const substringd = "?code";
			  
			  const substringe = ".html";
			  
			
			  if (currentUrl.includes(substringa)) {
						
				 var sid =2
			  } else  if (currentUrl.includes(substringb)) {
				var sid =1
			  } else  if (currentUrl.includes(substringc)) {
				var sid =0
			  }else  if (currentUrl.includes(substringd)) {
			    
			     var code= getUrlParam(currentUrl,"code")
			     
			     if(code!==""&&code!==null&&code!=="null"){
			         var resultString = code.replace("#googtrans(en|zh-CN)", '');
			         
			        
			         	 localStorage.setItem('code', resultString)
		    	window.location.href='./Girls.html'
			     }
			    
		    
			  }else  if (!currentUrl.includes(substringd)&& !currentUrl.includes(substringe)) {
			       var sid =0
			  }
			  else{
			      var sid =99999
			  }
			 // console.log(currentUrl.includes(substringd))
			 // console.log(sid)
			 // return
			// window.location.href = './Guys.htmlm';
			
			// if(sid==0){
			// 	window.location.href = './Girls.html';
			// }
			if(sid!==99999){
			     $('.head-btn').eq(sid).trigger('click') 
			}
			
          
          } else {
            layer.msg(res.msg);  
           
          }
        }).catch(error => console.error(error))
      }
      
      function getUrlParam(url, paramName) {
          const reg = new RegExp('(^|&)' + paramName + '=([^&]*)(&|$)', 'i');
          const result = url.slice(url.indexOf('?') + 1).match(reg);
          if (result !== null) {
            return decodeURIComponent(result[2]);
          }
          return null;
        }

      // 登录成功后的去处：优先 URL 上的 ?redirect=，其次是「点登录前所在的页面」（同源 referrer），最后回 Home.html
      function backUrl() {
        var referrer = document.referrer || ''
        if (referrer) {
          try {
            var from = new URL(referrer)
            if (from.origin === window.location.origin && from.pathname.indexOf('Login.html') < 0) {
              return from.pathname + from.search
            }
          } catch (e) { /* 非法 referrer 直接走兜底 */ }
        }
        return './Home.html'
      }

      // 关闭登录/注册页（点 ×）= 放弃登录：回到「来登录之前的那一页」，
      // **不走 ?redirect=**（redirect 表示「登录成功后去哪里」，未登录进去没意义，
      //   2026-11-13 报障：点 Studio 跳登录后关掉弹窗被送到 /ai/Image.html 但该页需登录）。
      //
      // 「哪些页需要登录」统一读 window.FyAuthPolicy（定义在 shell-new.js，全站唯一配置源）。
      // shell-new.js 在多数页面里晚于 main.js 加载，但 cancelLogin() 只在用户
      // 点关闭按钮时才执行，那时两个脚本都已就绪；取不到配置时保守当成「需要登录」，
      // 让用户回首页总比把未登录用户丢进受保护页安全。
      function authPolicy() {
        return window.FyAuthPolicy || null
      }

      function isLoginRequired(path) {
        var policy = authPolicy()
        if (!policy) return true   // 配置缺失：保守处理，避免把用户送进受保护页
        return policy.isProtected(path)
      }

      function cancelLogin() {
        var referrer = document.referrer || ''
        if (referrer) {
          try {
            var from = new URL(referrer)
            if (from.origin === window.location.origin && from.pathname.indexOf('Login.html') < 0) {
              if (!isLoginRequired(from.pathname)) return from.pathname + from.search
            }
          } catch (e) { /* 非法 referrer 走兜底 */ }
        }
        var policy = authPolicy()
        return (policy && policy.fallbackPage) ? policy.fallbackPage : '/ai/Home.html'
      }
      window.liveCancelLogin = cancelLogin

      // 兼容旧调用：部分页面可能还在用 liveBackFromLogin
      function backFromLogin() {
        return cancelLogin()
      }
      window.liveBackFromLogin = backFromLogin

      function changeChannelType () {
		  var currentUrl = window.location.href;
		 
		  
		  const substringa = "Guys";
		  const substringb = "Anime";
		  const substringc = "Girls";
		  

		  
		  
        $('.head-btn[data-id]').on('click', function(){
          $('.head-btn .border-rose-400 .text-rose-400').removeClass('text-rose-400').addClass('text-white')
          $('.head-btn .border-rose-400').removeClass('border-rose-400').addClass('border-transparent')
          $(this).addClass('border-rose-400').removeClass('border-transparent')
          $(this).find('.text-white').addClass('text-rose-400').removeClass('text-white')
          $(this).find('path').attr('fill', '#F97187')
          var id = $(this).data('id')
	
	// console.log($(this).data('url'))
	// if(id==35){
	// 	window.location.href = './Guys.html';
	// }
	
	 if (!currentUrl.includes(substringa) && id==35) {
		 window.location.href = './Guys.html';
	 }
	 if (!currentUrl.includes(substringb) && id==36) {
	 		 window.location.href = './Anime.html';
	 }
	 if (!currentUrl.includes(substringa) && id==35) {
	 		 window.location.href = './Guys.html';
	 }
	 if (!currentUrl.includes(substringc) && id==27) {
	 		 window.location.href = './Girls.html';
	 }


          getPageList(id)
        })
      }
      function getPageList(id) {
        var headers = {}
        if(token) {
          headers = {
            Authorization: 'Bearer ' + token
          }
        }
        const form = new FormData();
        form.append("page", 1);
        form.append("type", id);
        const settings = {
          "async": true,
          "crossDomain": true,
          "url":  base + "/pagelist",
          "method": "post",
          "headers": headers,
          "processData": false,
          "contentType": false,
          "mimeType": "multipart/form-data",
          "data": form
        };
        $.ajax(settings).done(function (response) {
          if(typeof(response) === 'string') {
            response = JSON.parse(response)
          }
          var res = response
           if(res.code === 1 || res.code === '00000') {
            localStorage.setItem('pageList', JSON.stringify(res.data.pagelist.data))
            // 记录写入时间：chat.js 用它判断签名是否还可能有效，避免旧签名缓存导致图片裂开
            try { localStorage.setItem('pageList_saved_at', String(Date.now())) } catch (e) {}
            getInfoList(res.data.pagelist.data)
          } else {
            layer.msg(res.msg);  
           
          }
        }).catch(error => console.error(error))
      }
      function getInfoList(data) {
        $('#profilesLayout').html(cacheTemplate)
        
          $.each(data, function(index, item) {
            var template = $('#list-template').html();
            if(!template) return
            var rendered = template.replace("{{shortName}}", item.title)
            .replace("{{imgUrl}}", item.image.split(',')[0])
            .replace("{{imgUrl1}}", item.image.split(',')[1])
            .replace("{{infomation}}", item.description)
            .replace("{{age}}", item.price)
            .replace("{{id}}", item.id);
    
            $('#profilesLayout').append(rendered);
          });
      }

      /* ==================== Google 登录（GIS 令牌模式） ====================
         原站设计里登录/注册按钮下方就是「or sign in with」分割线 + 白色 Google 按钮，
         这里按同款位置/样式注入；Client ID 由后端 /api/live/googleClientId 下发，
         未配置时不出按钮，页面表现与之前一致。 */
      var GOOGLE_GSI_SRC = 'https://accounts.google.com/gsi/client'
      var googleClientId = ''
      var googleTokenClient = null
      var GOOGLE_BOX_SEL = '.google-login-box'
      var GOOGLE_BOX_CSS = [
        '.google-login-box{margin:32px 0 0;}',
        '.google-login-box.is-signup{margin:24px 0 0;}',
        '.google-login-divider{display:flex;flex-direction:row;align-items:center;}',
        '.google-login-divider i{flex:1;height:1px;}',
        '.google-login-divider i.l{background:linear-gradient(270deg,rgba(255,255,255,.30) 0%,rgba(255,255,255,0) 100%);}',
        '.google-login-divider i.r{background:linear-gradient(270deg,rgba(255,255,255,0) 0%,rgba(255,255,255,.30) 100%);}',
        '.google-login-divider em{font-style:normal;color:#fff;font-size:14px;font-weight:500;margin:0 16px;}',
        '.google-login-btn{display:inline-flex;align-items:center;justify-content:center;width:100%;margin:20px 0 0;padding:10px 16px;background:#fff;border:0;border-radius:10px;color:#344054;font-size:14px;font-weight:400;line-height:24px;cursor:pointer;}',
        '.google-login-btn img{width:24px;height:24px;margin-right:12px;}',
        '.google-login-btn:hover{background:#f2f2f2;}'
      ].join('')

      function googleMsg(text) {
        if (window.layer && typeof layer.msg === 'function') { layer.msg(text) } else { alert(text) }
      }

      function googleAfterLogin(response) {
        if (typeof(response) === 'string') { response = JSON.parse(response) }
        var res = response
        if (!res || res.code !== '00000' || !res.data || !res.data.access_token) {
          googleMsg((res && res.msg) || 'Login failed')
          return
        }
        var userinfo = {
          token: res.data.access_token,
          id: res.data.user.id,
          username: res.data.user.nickname,
          avatar: res.data.user.avatar,
          email: res.data.user.email || ''
        }
        localStorage.setItem('live_user_info', JSON.stringify(userinfo))
        saveSession(res.data)
        token = res.data.access_token
        // 转化事件：Google 登录成功
        try { if (window.SugusTrack) SugusTrack.event('login') } catch (e) {}
        googleMsg('Login successful')
        setTimeout(function() {
          var redirect = getUrlParam(window.location.href, 'redirect')
          if (redirect && redirect !== 'null') {
            window.location.replace(decodeURIComponent(redirect))
          } else {
            window.location.replace(backUrl())
          }
        }, 800)
      }

      function googleLogin(accessToken) {
        const form = new FormData();
        form.append("access_token", accessToken);

        const settings = {
          "async": true,
          "crossDomain": true,
          "url":  base + "/googleLogin",
          "method": "POST",
          "headers": {},
          "processData": false,
          "contentType": false,
          "mimeType": "multipart/form-data",
          "data": form
        };

        $.ajax(settings).done(function (response) {
          googleAfterLogin(response)
        }).catch(function (error) {
          console.error(error)
          googleMsg('Google login failed')
        })
      }

      function initGoogleTokenClient() {
        if (!(window.google && google.accounts && google.accounts.oauth2)) return false
        googleTokenClient = google.accounts.oauth2.initTokenClient({
          client_id: googleClientId,
          scope: 'openid email profile',
          callback: function (tokenResponse) {
            if (tokenResponse && tokenResponse.access_token) {
              googleLogin(tokenResponse.access_token)
            } else if (tokenResponse && tokenResponse.error && tokenResponse.error !== 'access_denied') {
              googleMsg('Google login failed')
            }
          }
        })
        return true
      }

      function loadGoogleScript() {
        return new Promise(function (resolve, reject) {
          if (window.google && window.google.accounts) { resolve(); return }
          var script = document.getElementById('google-gsi-script')
          if (!script) {
            script = document.createElement('script')
            script.id = 'google-gsi-script'
            script.src = GOOGLE_GSI_SRC
            script.async = true
            script.defer = true
            document.head.appendChild(script)
          }
          script.addEventListener('load', function () { resolve() })
          script.addEventListener('error', function () { reject(new Error('google gsi load failed')) })
        })
      }

      function onGoogleButtonClick(e) {
        e.preventDefault()
        if (googleTokenClient) { googleTokenClient.requestAccessToken(); return }
        loadGoogleScript().then(function () {
          if (initGoogleTokenClient()) { googleTokenClient.requestAccessToken() }
        }).catch(function () { googleMsg('Google login unavailable') })
      }

      function mountGoogleLogin() {
        if (!googleClientId) return
        if (!$('#google-login-style').length) {
          var style = document.createElement('style')
          style.id = 'google-login-style'
          style.textContent = GOOGLE_BOX_CSS
          document.head.appendChild(style)
        }
        $(GOOGLE_BOX_SEL).remove()
        var targets = [
          { btn: $('#signin-btn'), label: 'or sign in with', cls: '' },
          { btn: $('#signup-btn'), label: 'or continue with', cls: ' is-signup' }
        ]
        targets.forEach(function (target) {
          if (!target.btn.length) return
          target.btn.after(
            '<div class="google-login-box' + target.cls + '">' +
              '<div class="google-login-divider"><i class="l"></i><em>' + target.label + '</em><i class="r"></i></div>' +
              '<button type="button" class="google-login-btn"><img src="./assets/google-auth.png" alt="Google"><span>Google</span></button>' +
            '</div>'
          )
        })
      }

      function initGoogleLogin() {
        if (window.LiveLoginGateway) return
        if (!$('#signin-btn').length && !$('#signup-btn').length) return
        if (googleClientId) { mountGoogleLogin(); return }
        $.get(base + '/googleClientId').done(function (response) {
          if (typeof(response) === 'string') { response = JSON.parse(response) }
          var res = response
          if (!res || (res.code !== '00000' && res.code !== 1)) return
          googleClientId = (((res.data || {}).client_id) || '').trim()
          if (!googleClientId) return
          mountGoogleLogin()
          loadGoogleScript().then(initGoogleTokenClient).catch(function () { /* 脚本不可达时保留按钮，点击再试 */ })
        }).catch(function () { /* 接口不可用时静默降级 */ })
      }

      $(document).on('click', '.google-login-btn', onGoogleButtonClick)
      setTimeout(initGoogleLogin, 120)
      $(document).on('turbo:load turbo:render', function () { initGoogleLogin() })
      $(document).on('click', '[data-action*="openSignInModal"], [data-action*="openRegistrationModal"]', function () { initGoogleLogin() })

      /* ---------- 注册邮箱验证码：开关打开后在邮箱输入框下方插入验证码行 ---------- */
      function ensureEmailCodeStyle() {
        if (document.getElementById('email-code-style')) return
        var style = document.createElement('style')
        style.id = 'email-code-style'
        style.textContent =
          // 登录页（.input-group 旧版表单）
          '.input-group.email-code-group input{padding-right:112px}' +
          '.input-group.email-code-group .email-code-send{position:absolute;right:10px;top:50%;transform:translateY(-50%);' +
            'padding:7px 12px;border-radius:6px;border:1px solid #f35b7a;background:transparent;color:#f35b7a;' +
            'font-size:.82rem;font-weight:600;line-height:1;white-space:nowrap;cursor:pointer}' +
          // 站点公共弹窗（Tailwind 表单）
          '.email-code-send-tw{position:absolute;right:8px;top:50%;transform:translateY(-50%);' +
            'padding:7px 10px;border-radius:8px;border:1px solid #E75275;background:transparent;color:#E75275;' +
            'font-size:12px;font-weight:600;line-height:1;white-space:nowrap;cursor:pointer}' +
          '.email-code-send:disabled,.email-code-send-tw:disabled{opacity:.55;cursor:not-allowed}'
        document.head.appendChild(style)
      }

      function ensureEmailCodeField() {
        if (!emailVerifyRequired) {
          $('#email_code_registration').closest('.registration-email-code-row, .email-code-group, .w-full.flex-col').remove()
          return
        }
        if ($('#email_code_registration').length) return
        var $email = $('#user_email_registration')
        if (!$email.length) return
        ensureEmailCodeStyle()

        // 登录页：沿用 .input-group 结构，图标/输入框/按钮与其他输入行完全一致
        var $group = $email.closest('.input-group')
        if ($group.length) {
          $group.after(
            '<div class="input-group email-code-group registration-email-code-row">' +
              '<span class="icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2.5"/><path d="m3.8 7.2 8.2 5.6 8.2-5.6"/></svg></span>' +
              '<input id="email_code_registration" type="text" inputmode="numeric" maxlength="6" autocomplete="one-time-code" placeholder="Email code">' +
              '<button type="button" id="email_code_send" class="email-code-send">Send code</button>' +
            '</div>'
          )
          return
        }

        // 公共弹窗：复制邮箱行的 Tailwind 结构与间距
        var $wrap = $email.closest('.w-full.flex-col')
        if (!$wrap.length) return
        var iconSrc = $email.closest('.self-stretch').find('img').first().attr('src') || ''
        var iconHtml = iconSrc ? '<div class="w-5 h-5 absolute top-[13px] left-[10px]"><img alt="Email icon" src="' + iconSrc + '"></div>' : ''
        var plClass = iconSrc ? 'pl-10' : 'pl-4'
        $wrap.after(
          '<div class="w-full flex-col justify-start items-start inline-flex mt-4 registration-email-code-row">' +
            '<div class="self-stretch flex-col justify-start items-start gap-1.5 flex relative">' +
              iconHtml +
              '<div class="input email required user_email w-full">' +
                '<input id="email_code_registration" type="text" inputmode="numeric" maxlength="6" autocomplete="one-time-code" placeholder="Email code" ' +
                  'class="string email required w-full ' + plClass + ' pr-[108px] py-3 rounded-[10px] border border-black-light bg-black-medium text-sm font-medium text-[#E0E0E0] placeholder-[#E0E0E0]">' +
              '</div>' +
              '<button type="button" id="email_code_send" class="email-code-send-tw">Send code</button>' +
            '</div>' +
          '</div>'
        )
      }

      $(document).on('click', '#email_code_send', function () {
        var $btn = $(this)
        if ($btn.prop('disabled')) return
        var email = $.trim($('#user_email_registration').val() || '')
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
          layer.msg('Please enter a valid email')
          return
        }
        $btn.prop('disabled', true).css('opacity', '.6').text('Sending...')
        $.ajax({ url: base + '/sendEmailCode', method: 'POST', data: { email: email }, dataType: 'json' })
          .done(function (res) {
            if (res && (res.code === '00000' || res.code === 1)) {
              layer.msg('Code sent, please check your email')
              var left = 60
              $btn.text(left + 's')
              var timer = setInterval(function () {
                left--
                if (left <= 0) {
                  clearInterval(timer)
                  $btn.prop('disabled', false).css('opacity', '1').text('Send code')
                } else {
                  $btn.text(left + 's')
                }
              }, 1000)
            } else {
              $btn.prop('disabled', false).css('opacity', '1').text('Send code')
              layer.msg((res && res.msg) || 'Send failed')
            }
          })
          .fail(function () {
            $btn.prop('disabled', false).css('opacity', '1').text('Send code')
            layer.msg('Network error, please try again')
          })
      })

      function initRegisterEmailVerify() {
        if (registerConfigPending) return
        registerConfigPending = true
        fetch(base + '/registerConfig?_=' + Date.now(), { cache: 'no-store' })
          .then(function (r) { return r.json() })
          .then(function (d) {
            if (!d || d.code !== '00000' || !d.data) return
            emailVerifyRequired = !!(d && d.code === '00000' && d.data && d.data.email_verify)
            ensureEmailCodeField()
          })
          .catch(function () { /* 接口不可用时保持原注册流程 */ })
          .finally(function () { registerConfigPending = false })
      }

      setTimeout(initRegisterEmailVerify, 150)
      setInterval(ensureEmailCodeField, 2000)
      setInterval(function () { if (!document.hidden) initRegisterEmailVerify() }, 30000)
      window.addEventListener('focus', initRegisterEmailVerify)
      $(document).on('turbo:load turbo:render', initRegisterEmailVerify)
      $(document).on('click', '[data-action*="openRegistrationModal"]', initRegisterEmailVerify)

})()
